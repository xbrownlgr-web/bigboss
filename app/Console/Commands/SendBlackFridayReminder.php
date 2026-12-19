<?php

namespace App\Console\Commands;

use App\Models\AppSetting;
use App\Models\User;
use App\Models\VipSubscription;
use App\Services\ExpoPushService;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;

/**
 * Rappel push Black Friday programmé matin (09h00) et soir (18h30) pendant les 5 jours de la promo.
 * S'arrête automatiquement dès que la date de fin du Black Friday est dépassée.
 */
class SendBlackFridayReminder extends Command
{
    protected $signature = 'bigboss:send-black-friday-reminder {--slot=morning : Creneau (morning ou evening)}';

    protected $description = 'Envoie le rappel push Black Friday VIP (09h00 et 18h30) pendant les 5 jours de promo.';

    public function handle(ExpoPushService $push): int
    {
        $bf = AppSetting::blackFriday();

        if (! $bf['active']) {
            $this->info('Black Friday terminé : aucun rappel envoyé.');

            return self::SUCCESS;
        }

        $tz = config('app.timezone', 'Africa/Porto-Novo');
        $now = now($tz);
        $today = $now->toDateString();
        $slot = $this->option('slot') === 'evening' ? 'evening' : 'morning';
        $dbKey = 'bf_reminder_sent_' . $slot;
        $lockKey = 'bf_reminder_lock:' . $today . ':' . $slot;

        // Déduplication persistante en base (résiste aux redémarrages Render pendant la fenêtre de rattrapage).
        if (AppSetting::query()->where('key', $dbKey)->value('value') === $today) {
            $this->info('Rappel Black Friday déjà envoyé sur ce créneau.');

            return self::SUCCESS;
        }

        if (! Cache::add($lockKey, true, now()->addMinutes(10))) {
            $this->info('Rappel Black Friday déjà en cours sur ce créneau.');

            return self::SUCCESS;
        }

        $endsAt = Carbon::parse($bf['ends_at'])->setTimezone($tz);
        $hoursLeft = max(1, (int) $now->diffInHours($endsAt, false));
        $daysLeft = (int) ceil($hoursLeft / 24);
        $pct = $bf['max_discount_percent'] > 0 ? $bf['max_discount_percent'] : 83;
        $single = number_format($bf['single_price'], 0, ',', ' ');
        $pack = number_format($bf['pack_price'], 0, ',', ' ');

        if ($hoursLeft <= 12) {
            $title = "⏳ DERNIÈRES HEURES Black Friday (-{$pct} %)";
            $body = "Ce soir à 23h59 c’est terminé ! Prenez 1 VIP à {$single} FCFA ou TOUT le VIP à {$pack} FCFA avant le retour aux prix normaux.";
        } elseif ($daysLeft <= 1) {
            $title = "🔥 Dernier jour Black Friday · -{$pct} % !";
            $body = "Plus que quelques heures : 1 VIP au choix à {$single} FCFA ou tout le Pack VIP (5 catégories) à {$pack} FCFA/mois.";
        } elseif ($slot === 'evening') {
            $title = "🖤 Rappel Black Friday · Plus que {$daysLeft} jours";
            $body = "Ne ratez pas les coupons de ce soir : 1 VIP à {$single} FCFA ou TOUT le VIP à {$pack} FCFA (-{$pct} %).";
        } else {
            $title = "🖤 BLACK FRIDAY BIG BOSS · -{$pct} % (J-{$daysLeft})";
            $body = "Offre limitée : 1 VIP au choix à {$single} FCFA ou TOUT le VIP (5 catégories) à {$pack} FCFA au lieu de 30 000 FCFA !";
        }

        // Ne pas déranger les membres qui ont déjà le Pack Complet actif.
        $packUserIds = VipSubscription::query()
            ->active()
            ->where('level', AppSetting::ALL_VIP_LEVEL)
            ->select('user_id');

        $targets = User::query()->whereNull('account_deleted_at')->whereNotIn('id', $packUserIds);
        $eligibleWithToken = (clone $targets)
            ->where('is_active', true)
            ->whereNotNull('fcm_token')
            ->where('fcm_token', 'like', 'ExponentPushToken[%')
            ->exists();

        $sent = $push->sendToUsers(
            $targets,
            $title,
            $body,
            ['type' => 'vip', 'event' => 'black_friday'],
        );

        // Si Expo était temporairement indisponible alors qu'il y avait des appareils éligibles,
        // on laisse le prochain passage (5 min plus tard) réessayer automatiquement.
        if ($eligibleWithToken && $sent === 0) {
            Cache::forget($lockKey);
            $this->warn("Rappel Black Friday ({$slot}) en échec temporaire Expo : nouvelle tentative au prochain créneau.");

            return self::FAILURE;
        }

        AppSetting::query()->updateOrCreate(
            ['key' => $dbKey],
            [
                'group' => 'system',
                'label' => 'Dernier rappel Black Friday (' . $slot . ')',
                'value' => $today,
                'type' => 'text',
            ],
        );
        cache()->forget('app_setting_' . $dbKey);

        $this->info("Rappel Black Friday ({$slot}) envoyé à {$sent} appareil(s).");

        return self::SUCCESS;
    }
}
