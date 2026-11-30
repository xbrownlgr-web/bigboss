<?php

namespace App\Console\Commands;

use App\Models\Pronostic;
use App\Services\ExactScoreGenerator;
use App\Services\ExpoPushService;
use App\Services\FixtureService;
use App\Services\OddsService;
use App\Services\PronosticSettlementService;
use App\Services\SpecialMarketsGenerator;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Récupère les résultats réels des matchs (Highlightly), valide les combinés gagnants
 * et notifie les utilisateurs (« Coupon VIP cote X est validé. Boomm »).
 * Lancé automatiquement toutes les heures (voir routes/console.php).
 */
class SettlePronostics extends Command
{
    protected $signature = 'binho:settle-pronostics {--date= : Limiter à une date de matchs (YYYY-MM-DD).}';

    protected $description = 'Valide les combinés dont les matchs sont terminés et notifie les coupons gagnants.';

    public function __construct(
        private readonly FixtureService $fixtures,
        private readonly PronosticSettlementService $settlement,
        private readonly ExpoPushService $push,
        private readonly OddsService $odds,
    ) {
        parent::__construct();
    }

    public function handle(): int
    {
        $query = Pronostic::query()
            ->whereNull('result_status')
            ->whereNotNull('match_date');

        if ($this->option('date')) {
            $query->whereDate('match_date', Carbon::parse($this->option('date'))->toDateString());
        } else {
            // Inutile de s'acharner sur de vieux combinés jamais terminés : fenêtre de 3 jours.
            $query->whereDate('match_date', '>=', Carbon::today()->subDays(3)->toDateString())
                ->whereDate('match_date', '<=', Carbon::today()->toDateString());
        }

        $pending = $query->orderBy('match_date')->get();

        if ($pending->isEmpty()) {
            $this->info('Aucun combiné en attente de résultat.');

            return self::SUCCESS;
        }

        $settled = 0;
        $won = 0;
        $notified = 0;

        foreach ($pending as $pronostic) {
            $events = array_values(array_filter($pronostic->evenements ?? [], 'is_array'));

            // Rien à demander tant qu'aucun match n'a pu se terminer (coup d'envoi + 1 h 50).
            $finishedSoon = collect($events)->contains(fn ($event) => empty($event['kickoff_at'])
                || Carbon::parse($event['kickoff_at'])->addMinutes(110)->isPast());

            if (! $finishedSoon) {
                continue;
            }

            $verdict = $this->settlement->settle($pronostic, $this->resultsFor($events, $pronostic->match_date->toDateString()));

            if ($verdict === null) {
                continue;
            }

            $pronostic->update(['result_status' => $verdict, 'result_checked_at' => now()]);
            $settled++;

            if ($verdict === 'won' && ! $pronostic->result_notified_at) {
                $notified += $this->notifyWon($pronostic);
                app(\App\Services\PronosticEmailService::class)->notifyValidated($pronostic);
                $pronostic->update(['result_notified_at' => now()]);
                $won++;
            }
        }

        $this->info("{$settled} combiné(s) réglé(s), {$won} gagnant(s), {$notified} notification(s) envoyée(s).");

        return self::SUCCESS;
    }

    /**
     * Résultats football (Highlightly, par championnat et date de chaque match) et basket /
     * handball (scores finaux de The Odds API), indexés par identifiant de match.
     *
     * @param array<int, array<string, mixed>> $events
     * @return array<int|string, array<string, mixed>>
     */
    private function resultsFor(array $events, string $date): array
    {
        $results = [];

        try {
            $results = $this->fixtures->resultsForEvents($events, $date);
        } catch (Throwable $exception) {
            Log::warning('Résultats football indisponibles pour la validation des combinés.', [
                'date' => $date,
                'error' => $exception->getMessage(),
            ]);
        }

        // Pour Cartons et Buteurs : on charge les événements du match terminé (cartons jaunes + buteurs).
        $needsMatchEvents = ['yellow_cards_over', 'yellow_cards_under', 'team_yellow_cards_over', 'anytime_scorer', 'first_scorer', 'brace'];
        foreach ($events as $event) {
            $fixtureId = isset($event['fixture_id']) ? (int) $event['fixture_id'] : 0;
            $key = (string) ($event['selection_key'] ?? '');
            if (
                $fixtureId > 0
                && in_array($key, $needsMatchEvents, true)
                && ! empty($results[$fixtureId]['finished'])
                && ! isset($results[$fixtureId]['yellow_cards'])
                && ! isset($results[$fixtureId]['scorers'])
            ) {
                $details = $this->fixtures->matchEvents($fixtureId);
                if (is_array($details)) {
                    $results[$fixtureId] = [...$results[$fixtureId], ...$details];
                }
            }
        }

        $sports = collect($events)
            ->filter(fn ($event) => ($event['sport'] ?? 'football') !== 'football' && ! empty($event['odds_key']))
            ->pluck('odds_key')
            ->unique();

        foreach ($sports as $sport) {
            foreach ($this->odds->scores($sport) as $eventId => $score) {
                $results[$eventId] = [
                    'home_goals' => $score['home_score'],
                    'away_goals' => $score['away_score'],
                    'finished' => $score['completed'],
                    'state' => $score['completed'] ? 'Finished' : 'In progress',
                ];
            }
        }

        return $results;
    }

    private function notifyWon(Pronostic $pronostic): int
    {
        // Score exact trouvé : le score et le match, la meilleure publicité pour l'offre.
        if ($pronostic->niveau === ExactScoreGenerator::LEVEL) {
            $event = $pronostic->evenements[0] ?? [];

            return $this->push->sendToActiveUsers(
                '🎯 Score exact trouvé !',
                '✅ ' . ($event['match'] ?? 'Le match') . ' : ' . ($event['score'] ?? '') . ' — BIG BOSS avait annoncé ce score exact. Boomm 💥',
                [
                    'type' => 'pronostic',
                    'event' => 'won',
                    'pronostic_id' => $pronostic->id,
                    'niveau' => $pronostic->niveau,
                ],
            );
        }

        if ($pronostic->niveau === SpecialMarketsGenerator::LEVEL_GROSSES_COTES) {
            $odd = number_format((float) ($pronostic->cote_totale ?? $pronostic->odds), 2, ',', ' ');

            return $this->push->sendToActiveUsers(
                '🔥 Grosse cote validée !',
                "🏆 Le combiné VIP Grosses cotes (cote {$odd}) est validé ! Boomm 💥",
                [
                    'type' => 'pronostic',
                    'event' => 'won',
                    'pronostic_id' => $pronostic->id,
                    'niveau' => $pronostic->niveau,
                ],
            );
        }

        if ($pronostic->niveau === SpecialMarketsGenerator::LEVEL_BUTEURS) {
            $event = $pronostic->evenements[0] ?? [];

            return $this->push->sendToActiveUsers(
                '⚽ Buteur validé !',
                '✅ ' . ($event['joueur'] ?? 'Buteur') . ' a marqué (' . ($event['match'] ?? '') . ') — BIG BOSS VIP Buteurs. Boomm 💥',
                [
                    'type' => 'pronostic',
                    'event' => 'won',
                    'pronostic_id' => $pronostic->id,
                    'niveau' => $pronostic->niveau,
                ],
            );
        }

        if ($pronostic->niveau === SpecialMarketsGenerator::LEVEL_CARTONS) {
            $event = $pronostic->evenements[0] ?? [];

            return $this->push->sendToActiveUsers(
                '🟨 Pronostic Cartons validé !',
                '✅ ' . ($event['pronostic'] ?? 'Cartons jaunes') . ' validé — BIG BOSS VIP Cartons. Boomm 💥',
                [
                    'type' => 'pronostic',
                    'event' => 'won',
                    'pronostic_id' => $pronostic->id,
                    'niveau' => $pronostic->niveau,
                ],
            );
        }

        $niveau = $pronostic->niveau ?: 'Combiné';
        $vip = $pronostic->is_vip ? 'VIP ' : '';
        $odd = number_format((float) ($pronostic->cote_totale ?? $pronostic->odds), 2, ',', ' ');

        return $this->push->sendToActiveUsers(
            "✅ Coupon {$vip}{$niveau} validé !",
            "🏆 Le coupon {$vip}{$niveau} cote {$odd} est validé. Boomm 💥",
            [
                'type' => 'pronostic',
                'event' => 'won',
                'pronostic_id' => $pronostic->id,
                'niveau' => $niveau,
            ],
        );
    }
}
