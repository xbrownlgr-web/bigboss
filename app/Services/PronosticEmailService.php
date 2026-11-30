<?php

namespace App\Services;

use App\Mail\BigBossAutoMail;
use App\Models\AppSetting;
use App\Models\Pronostic;
use App\Models\User;
use App\Models\VipSubscription;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Throwable;

/**
 * E-mails automatiques de conversion VIP pour les marchés phares BIG BOSS :
 *  - Grosses cotes, Score exact, Cartons jaunes et Buteurs
 *  - À la publication (« disponible sur BIG BOSS ») ET à la validation (« validé ! »)
 *
 * Respecte un plafond quotidien prudent (75 destinataires/jour pour préserver la marge
 * Gmail Apps Script 100/jour pour les e-mails transactionnels : mot de passe, dépôts, bienvenue).
 */
class PronosticEmailService
{
    private const DAILY_BUDGET = 75;

    private const PER_EVENT_LIMIT_PUBLISHED = 20;

    private const PER_EVENT_LIMIT_VALIDATED = 35;

    /**
     * Envoie un e-mail de conversion dès qu'une Grosse cote, un Score exact, un Carton ou un Buteur est publié.
     */
    public function notifyPublished(Pronostic $pronostic): int
    {
        $niveau = (string) $pronostic->niveau;
        if (! in_array($niveau, [
            SpecialMarketsGenerator::LEVEL_GROSSES_COTES,
            SpecialMarketsGenerator::LEVEL_CARTONS,
            SpecialMarketsGenerator::LEVEL_BUTEURS,
            ExactScoreGenerator::LEVEL,
        ], true)) {
            return 0;
        }

        // Un seul e-mail par catégorie et par demi-journée pour ne pas spammer les clients.
        $slotKey = 'pronostic_mail_pub:' . now()->toDateString() . ':' . $niveau . ':' . (now()->hour < 14 ? 'am' : 'pm');
        if (! Cache::add($slotKey, true, now()->addHours(12))) {
            return 0;
        }

        $matchName = $this->matchName($pronostic);
        $odd = number_format((float) ($pronostic->cote_totale ?? $pronostic->odds), 2, ',', ' ');
        $bf = AppSetting::blackFriday();
        $promoLine = $bf['active']
            ? sprintf(
                'Offre Black Friday en cours : accédez à cette catégorie pour seulement %s FCFA ou débloquez TOUT le VIP (5 catégories) à %s FCFA (-%d %%) !',
                number_format($bf['single_price'], 0, ',', ' '),
                number_format($bf['pack_price'], 0, ',', ' '),
                max(1, (int) $bf['max_discount_percent']),
            )
            : 'Ouvrez l’application BIG BOSS dès maintenant pour débloquer ce pronostic avant le coup d’envoi.';

        [$subject, $title, $badge, $highlightTitle, $highlightSub, $lead] = match ($niveau) {
            SpecialMarketsGenerator::LEVEL_GROSSES_COTES => [
                "🔥 Grosse cote de {$matchName} (cote {$odd}) disponible sur BIG BOSS !",
                "La grosse cote de {$matchName} est disponible",
                'GROSSE COTE VIP',
                "Cote totale {$odd} · {$matchName}",
                'Combiné haute cote analysé · Prêt dans l’application BIG BOSS',
                "Une nouvelle Grosse cote incluant {$matchName} (cote totale {$odd}) vient d’être publiée sur l’application BIG BOSS.",
            ],
            ExactScoreGenerator::LEVEL => [
                "🎯 Score exact de {$matchName} disponible sur BIG BOSS !",
                "Le score exact de {$matchName} est en ligne",
                'SCORE EXACT VIP',
                "Analyse Score exact · {$matchName}",
                'Modèle Poisson & Dixon-Coles · Disponible maintenant',
                "Notre analyse Score exact pour {$matchName} vient d’être publiée dans l’application BIG BOSS.",
            ],
            SpecialMarketsGenerator::LEVEL_CARTONS => [
                "🟨 Pronostic Cartons jaunes de {$matchName} (cote {$odd}) disponible !",
                "Cartons jaunes sur {$matchName} disponible",
                'VIP CARTONS JAUNES',
                "Cote {$odd} · {$matchName}",
                'Sélection cartons jaunes à valeur positive',
                "Un pronostic ciblé Cartons jaunes (cote {$odd}) sur {$matchName} est disponible dès maintenant sur BIG BOSS.",
            ],
            default => [
                "⚽ Pronostic Buteur sur {$matchName} (cote {$odd}) disponible !",
                "Pronostic Buteur sur {$matchName} en ligne",
                'VIP BUTEURS',
                "Cote {$odd} · {$matchName}",
                'Buteur du jour analysé sur données réelles',
                "Notre pronostic Buteur (cote {$odd}) sur {$matchName} vient d’être publié sur l’application BIG BOSS.",
            ],
        };

        return $this->sendCampaign(
            $niveau,
            self::PER_EVENT_LIMIT_PUBLISHED,
            $subject,
            $title,
            $badge,
            ['badge' => $badge, 'title' => $highlightTitle, 'subtitle' => $highlightSub],
            [
                $lead,
                $promoLine,
                'Connectez-vous à BIG BOSS → onglet Pronostics pour consulter la sélection complète avant le début du match.',
            ],
            prioritizeNonSubscribers: true,
        );
    }

    /**
     * Envoie un e-mail de preuve sociale & conversion dès qu'une Grosse cote, Score exact,
     * Carton jaune ou Buteur est VALIDÉ (« won »).
     */
    public function notifyValidated(Pronostic $pronostic): int
    {
        $niveau = (string) $pronostic->niveau;
        if (! in_array($niveau, [
            SpecialMarketsGenerator::LEVEL_GROSSES_COTES,
            SpecialMarketsGenerator::LEVEL_CARTONS,
            SpecialMarketsGenerator::LEVEL_BUTEURS,
            ExactScoreGenerator::LEVEL,
        ], true)) {
            return 0;
        }

        $dedupeKey = 'pronostic_mail_won:' . $pronostic->id;
        if (! Cache::add($dedupeKey, true, now()->addDays(7))) {
            return 0;
        }

        $event = is_array($pronostic->evenements[0] ?? null) ? $pronostic->evenements[0] : [];
        $matchName = $this->matchName($pronostic);
        $odd = number_format((float) ($pronostic->cote_totale ?? $pronostic->odds), 2, ',', ' ');
        $bf = AppSetting::blackFriday();
        $promoLine = $bf['active']
            ? sprintf(
                'Ne ratez pas les prochains coups gagnants : avec le Black Friday BIG BOSS, accédez à 1 VIP pour %s FCFA ou à TOUT le VIP pour %s FCFA (-%d %%) !',
                number_format($bf['single_price'], 0, ',', ' '),
                number_format($bf['pack_price'], 0, ',', ' '),
                max(1, (int) $bf['max_discount_percent']),
            )
            : 'Rejoignez le VIP sur l’application BIG BOSS pour recevoir les prochains pronostics gagnants avant le coup d’envoi.';

        [$subject, $title, $badge, $highlightTitle, $highlightSub, $lead] = match ($niveau) {
            SpecialMarketsGenerator::LEVEL_GROSSES_COTES => [
                "✅ VALIDÉ ! La grosse cote de {$matchName} (cote {$odd}) est passée 💥",
                "Grosse cote de {$matchName} validée !",
                'VALIDÉ · GROSSE COTE',
                "✅ Cote {$odd} validée · {$matchName}",
                'Nos membres VIP Grosses cotes viennent d’encaisser !',
                "BOOMM ! La grosse cote incluant {$matchName} (cote totale {$odd}) annoncée sur BIG BOSS vient d’être validée.",
            ],
            ExactScoreGenerator::LEVEL => [
                "🎯 SCORE EXACT TROUVÉ sur {$matchName} (" . ($event['score'] ?? '') . ') !',
                "Score exact trouvé sur {$matchName} !",
                'VALIDÉ · SCORE EXACT',
                '🎯 ' . $matchName . ' : ' . ($event['score'] ?? 'Score exact'),
                'Annoncé en avance dans BIG BOSS VIP Score exact',
                "INCROYABLE ! Le score exact de {$matchName} (" . ($event['score'] ?? '') . ') annoncé par BIG BOSS vient de passer !',
            ],
            SpecialMarketsGenerator::LEVEL_CARTONS => [
                "🟨 VALIDÉ ! Cartons jaunes sur {$matchName} (cote {$odd}) 💥",
                "Pronostic Cartons de {$matchName} validé !",
                'VALIDÉ · CARTONS JAUNES',
                "✅ Cote {$odd} validée · {$matchName}",
                (string) ($event['pronostic'] ?? 'Pronostic cartons jaunes validé'),
                "Le pronostic Cartons jaunes sur {$matchName} (cote {$odd}) vient d’être validé sur BIG BOSS !",
            ],
            default => [
                "⚽ VALIDÉ ! " . ($event['joueur'] ?? 'Buteur') . " a marqué sur {$matchName} (cote {$odd}) 💥",
                'Pronostic Buteur validé !',
                'VALIDÉ · BUTEURS',
                '⚽ ' . ($event['joueur'] ?? 'Buteur') . " · Cote {$odd}",
                "{$matchName} — Validé dans BIG BOSS VIP Buteurs",
                'BOOMM ! ' . ($event['joueur'] ?? 'Notre buteur') . " a bien marqué lors de {$matchName} (cote {$odd}), comme annoncé sur BIG BOSS !",
            ],
        };

        return $this->sendCampaign(
            $niveau,
            self::PER_EVENT_LIMIT_VALIDATED,
            $subject,
            $title,
            $badge,
            ['badge' => $badge, 'title' => $highlightTitle, 'subtitle' => $highlightSub],
            [
                $lead,
                $promoLine,
                'Ouvrez l’application BIG BOSS dès maintenant pour découvrir les prochaines analyses du jour.',
            ],
            prioritizeNonSubscribers: true,
        );
    }

    /**
     * @param array{badge?: string, title: string, subtitle?: string} $highlightBox
     * @param array<int, string> $paragraphs
     */
    private function sendCampaign(
        string $niveau,
        int $limit,
        string $subject,
        string $title,
        string $badge,
        array $highlightBox,
        array $paragraphs,
        bool $prioritizeNonSubscribers = true,
    ): int {
        $todayKey = 'pronostic_mail_daily_count:' . now()->toDateString();
        $alreadySentToday = (int) Cache::get($todayKey, 0);
        $remaining = max(0, self::DAILY_BUDGET - $alreadySentToday);

        if ($remaining === 0) {
            return 0;
        }

        $take = min($limit, $remaining);
        $query = User::query()
            ->where('is_active', true)
            ->whereNull('account_deleted_at')
            ->whereNotNull('email')
            ->where('email', 'like', '%@%');

        if ($prioritizeNonSubscribers) {
            $subscribedIds = VipSubscription::query()
                ->active()
                ->whereIn('level', [$niveau, AppSetting::ALL_VIP_LEVEL])
                ->select('user_id');
            $query->whereNotIn('id', $subscribedIds);
        }

        // Rotation douce des destinataires pour toucher des comptes frais sans surcharger un seul compte.
        $cursorKey = 'pronostic_mail_cursor:' . $niveau;
        $lastId = (int) Cache::get($cursorKey, 0);

        $recipients = (clone $query)
            ->where('id', '>', $lastId)
            ->orderBy('id')
            ->limit($take)
            ->get(['id', 'name', 'email']);

        if ($recipients->count() < $take && $lastId > 0) {
            $wrap = (clone $query)
                ->where('id', '<=', $lastId)
                ->orderBy('id')
                ->limit($take - $recipients->count())
                ->get(['id', 'name', 'email']);
            $recipients = $recipients->concat($wrap);
        }

        $sent = 0;
        $maxId = $lastId;

        foreach ($recipients as $user) {
            $maxId = $user->id;
            try {
                Mail::to($user->email)->send(new BigBossAutoMail(
                    mailSubject: $subject,
                    mailTitle: $title,
                    recipientName: $user->name ?: 'Champion',
                    paragraphs: $paragraphs,
                    badgeText: $badge,
                    highlightBox: $highlightBox,
                    ctaLabel: 'Ouvrir l’application BIG BOSS',
                    ctaUrl: (string) config('app.url'),
                ));
                $sent++;
            } catch (Throwable $exception) {
                Log::warning('PronosticEmailService : échec envoi e-mail.', [
                    'user_id' => $user->id,
                    'error' => $exception->getMessage(),
                ]);
                break;
            }
        }

        if ($sent > 0) {
            Cache::put($todayKey, $alreadySentToday + $sent, now()->endOfDay());
            Cache::put($cursorKey, $maxId, now()->addDays(7));
        }

        return $sent;
    }

    private function matchName(Pronostic $pronostic): string
    {
        $first = is_array($pronostic->evenements[0] ?? null) ? $pronostic->evenements[0] : [];
        $match = trim((string) ($first['match'] ?? ''));

        if ($match !== '') {
            return $match;
        }

        $home = trim((string) $pronostic->team_home);
        $away = trim((string) $pronostic->team_away);

        if ($home !== '' && $away !== '') {
            return "{$home} vs {$away}";
        }

        return (string) ($pronostic->competition ?: 'du jour');
    }
}
