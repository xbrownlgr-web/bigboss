<?php

namespace App\Console\Commands;

use App\Models\AppSetting;
use App\Models\Pronostic;
use App\Models\User;
use App\Models\VipSubscription;
use App\Services\ExactScoreGenerator;
use App\Services\ExpoPushService;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

class SendScheduledPronosticNotification extends Command
{
    protected $signature = 'binho:send-pronostic-notification {--batch= : N’envoyer que les notifications de cette génération}';

    protected $description = 'Envoie au plus une notification de pronostic due, en respectant un délai de deux minutes.';

    public function handle(ExpoPushService $push): int
    {
        $notification = DB::transaction(function () {
            $now = now();
            $query = DB::table('scheduled_pronostic_notifications')
                ->whereNull('sent_at')
                ->where('available_at', '<=', $now)
                ->where(function ($query) use ($now) {
                    $query->whereNull('claimed_at')
                        ->orWhere('claimed_at', '<', $now->copy()->subMinutes(5));
                });

            if ($batchId = $this->option('batch')) {
                $query->where('batch_id', $batchId);
            }

            $candidate = $query->orderBy('available_at')->orderBy('id')->lockForUpdate()->first();

            if (! $candidate) {
                return null;
            }

            $inFlight = DB::table('scheduled_pronostic_notifications')
                ->whereNull('sent_at')
                ->where('claimed_at', '>=', $now->copy()->subMinutes(5))
                ->exists();

            if ($inFlight) {
                return null;
            }

            $lastSentAt = DB::table('scheduled_pronostic_notifications')
                ->whereNotNull('sent_at')
                ->orderByDesc('sent_at')
                ->value('sent_at');

            // Comparaison à la minute près : un envoi fait à 08:00:40 libère le suivant à
            // 08:02:00, sinon il glisserait à 08:03 et l'écart deviendrait trois minutes.
            if ($lastSentAt && Carbon::parse($lastSentAt)->startOfMinute()->addMinutes(2)->isAfter($now)) {
                return null;
            }

            DB::table('scheduled_pronostic_notifications')
                ->where('id', $candidate->id)
                ->update(['claimed_at' => $now, 'updated_at' => $now]);

            return $candidate;
        });

        if (! $notification) {
            return self::SUCCESS;
        }

        $pronostic = Pronostic::find($notification->pronostic_id);

        if (! $pronostic) {
            DB::table('scheduled_pronostic_notifications')
                ->where('id', $notification->id)
                ->delete();

            return self::SUCCESS;
        }

        $level = $pronostic->niveau ?: 'Starter';
        $oddValue = (float) ($pronostic->cote_totale ?? $pronostic->odds);
        $showOdd = $oddValue >= 2.0;
        $odd = number_format($oddValue, 2);
        $oddTitle = $showOdd ? " · cote {$odd}" : '';
        $oddInline = $showOdd ? " (cote {$odd})" : '';

        $rawMatch = trim((string) ($pronostic->evenements[0]['match'] ?? ''));
        if ($rawMatch === '' && ! in_array(strtolower((string) $pronostic->team_home), ['', 'coupon', 'score'], true)) {
            $rawMatch = trim($pronostic->team_home . ' vs ' . $pronostic->team_away);
        }
        $match = $rawMatch !== '' && $rawMatch !== 'vs' ? $rawMatch : null;

        $data = [
            'type' => 'pronostic',
            'event' => 'published',
            'pronostic_id' => $pronostic->id,
            'niveau' => $level,
        ];

        if ($level === ExactScoreGenerator::LEVEL) {
            // Score exact : notifié dès qu'il est trouvé (jamais le score dans la notif ; cote affichée si >= 2.00).
            $subscriberIds = VipSubscription::query()
                ->active()
                ->whereIn('level', [$level, AppSetting::ALL_VIP_LEVEL])
                ->select('user_id');
            $matchLabel = $match ?? 'Match du jour';

            $push->sendToUsers(
                User::query()->whereIn('id', $subscriberIds),
                "🎯 Nouveau score exact{$oddTitle}",
                "{$matchLabel} : votre score exact{$oddInline} est disponible dans BIG BOSS.",
                $data,
            );

            $teaserKey = 'pronostics:score_teasers:' . now()->setTimezone(config('app.timezone'))->toDateString();
            $maxTeasers = (int) (AppSetting::value('ai_vip_teasers_per_day') ?? 2);

            if ((int) Cache::get($teaserKey, 0) < $maxTeasers) {
                Cache::put($teaserKey, (int) Cache::get($teaserKey, 0) + 1, now()->addDays(2));
                $push->sendToUsers(
                    User::query()->whereNotIn('id', $subscriberIds),
                    "🎯 Un score exact vient d’être trouvé{$oddTitle}",
                    "{$matchLabel} : score exact{$oddInline} réservé aux membres VIP. Jette un coup d’œil !",
                    $data,
                );
            }
        } elseif (in_array($level, AppSetting::VIP_LEVELS, true)) {
            $offerName = AppSetting::offerName($level);
            $subscriberIds = VipSubscription::query()
                ->active()
                ->whereIn('level', [$level, AppSetting::ALL_VIP_LEVEL])
                ->select('user_id');

            // Abonné actif du niveau (ou Pack Complet) : cote affichée uniquement si >= 2.00, jamais le pronostic.
            $push->sendToUsers(
                User::query()->whereIn('id', $subscriberIds),
                "💎 Coupon {$offerName}{$oddTitle}",
                $match
                    ? "{$match} : votre analyse est disponible dans l’application BIG BOSS."
                    : "Votre analyse est disponible dans l’application BIG BOSS.",
                $data,
            );

            // Non-abonnés : événement + cote si >= 2.00, sans jamais révéler le pronostic.
            $teaserKey = 'pronostics:vip_teasers:' . now()->setTimezone(config('app.timezone'))->toDateString();
            $maxTeasers = (int) (AppSetting::value('ai_vip_teasers_per_day') ?? 2);

            if ((int) Cache::get($teaserKey, 0) < $maxTeasers) {
                Cache::put($teaserKey, (int) Cache::get($teaserKey, 0) + 1, now()->addDays(2));
                $push->sendToUsers(
                    User::query()->whereNotIn('id', $subscriberIds),
                    "👀 Nouveau pronostic {$offerName}{$oddTitle}",
                    $match
                        ? "{$match} : nouveau pronostic{$oddInline} disponible dans {$offerName}. Jette un coup d’œil !"
                        : "Un nouveau pronostic{$oddInline} est disponible dans {$offerName}. Jette un coup d’œil dans l’application !",
                    $data,
                );
            }
        } else {
            $push->sendToActiveUsers(
                "🔥 Nouveau pronostic disponible{$oddTitle}",
                $match
                    ? "⚽ {$level} · {$match}{$oddInline} disponible maintenant sur BIG BOSS."
                    : "⚽ {$level}{$oddInline} disponible maintenant sur BIG BOSS.",
                $data,
            );
        }

        DB::table('scheduled_pronostic_notifications')
            ->where('id', $notification->id)
            ->update(['sent_at' => now(), 'claimed_at' => null, 'updated_at' => now()]);

        $this->info("Notification du pronostic #{$pronostic->id} envoyée.");

        return self::SUCCESS;
    }
}
