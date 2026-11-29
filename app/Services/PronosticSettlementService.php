<?php

namespace App\Services;

use App\Models\Pronostic;

/**
 * Détermine l'issue d'un combiné (gagné / perdu) à partir des résultats réels des matchs.
 * Prudence absolue : on ne déclare « gagné » que si TOUTES les sélections sont confirmées gagnantes.
 * La moindre incertitude (match non terminé, marché inconnu) laisse le combiné en attente (null).
 */
class PronosticSettlementService
{
    /**
     * @param array<int, array{home: string, away: string, home_goals: ?int, away_goals: ?int, finished: bool}> $resultsById
     * @return string|null 'won', 'lost', ou null (pas encore décidable)
     */
    public function settle(Pronostic $pronostic, array $resultsById): ?string
    {
        $events = $pronostic->evenements ?? [];

        if ($events === []) {
            return null;
        }

        $allWon = true;

        foreach ($events as $event) {
            $verdict = $this->settleLeg(is_array($event) ? $event : [], $resultsById);

            // Un combiné tombe dès qu'une seule sélection perd, même si les autres ne sont pas finies.
            if ($verdict === 'lost') {
                return 'lost';
            }

            if ($verdict !== 'won') {
                $allWon = false;
            }
        }

        return $allWon ? 'won' : null;
    }

    /**
     * @param array<string, mixed> $event
     * @param array<int, array{home_goals: ?int, away_goals: ?int, finished: bool}> $resultsById
     */
    private function settleLeg(array $event, array $resultsById): ?string
    {
        $key = $event['selection_key'] ?? null;
        $football = ($event['sport'] ?? 'football') === 'football';
        // Football : identifiant Highlightly ; basket / handball : identifiant The Odds API.
        $id = $football ? (isset($event['fixture_id']) ? (int) $event['fixture_id'] : null) : ($event['event_id'] ?? null);

        if ($key === null || $id === null || ! isset($resultsById[$id])) {
            return null;
        }

        $result = $resultsById[$id];

        if (empty($result['finished']) || $result['home_goals'] === null || $result['away_goals'] === null) {
            return null;
        }

        $home = (int) $result['home_goals'];
        $away = (int) $result['away_goals'];
        $line = isset($event['line']) ? (float) $event['line'] : null;

        return match ($key) {
            'home' => $home > $away ? 'won' : 'lost',
            'away' => $away > $home ? 'won' : 'lost',
            'draw' => $home === $away ? 'won' : 'lost',
            'home_draw' => $home >= $away ? 'won' : 'lost',
            'draw_away' => $away >= $home ? 'won' : 'lost',
            'home_away' => $home !== $away ? 'won' : 'lost',
            'btts_yes' => $home > 0 && $away > 0 ? 'won' : 'lost',
            'btts_no' => $home > 0 && $away > 0 ? 'lost' : 'won',
            'spread_home', 'spread_away' => $this->settleSpread($key, $home, $away, $line),
            'over', 'under' => $this->settleTotal($key, $home + $away, $line),
            // Score exact (offre Score exact) : gagné seulement si le score final est exactement celui annoncé.
            'exact_score' => isset($event['score_home'], $event['score_away'])
                ? ($home === (int) $event['score_home'] && $away === (int) $event['score_away'] ? 'won' : 'lost')
                : null,
            // Cartons jaunes (module Cartons) : nécessite les statistiques cartons réelles du match terminé.
            'yellow_cards_over', 'yellow_cards_under', 'team_yellow_cards_over' => $this->settleYellowCards($key, $event, $result),
            // Buteurs (module Buteurs) : nécessite la liste officielle des buteurs du match terminé.
            'anytime_scorer', 'first_scorer', 'brace' => $this->settleScorer($key, $event, $result),
            default => null,
        };
    }

    /**
     * @param array<string, mixed> $event
     * @param array<string, mixed> $result
     */
    private function settleYellowCards(string $key, array $event, array $result): ?string
    {
        $cards = $result['yellow_cards'] ?? null;
        $line = isset($event['line']) ? (float) $event['line'] : null;

        if (! is_array($cards) || $line === null || abs(($line - floor($line)) - 0.5) > 0.001) {
            return null;
        }

        $side = (string) ($event['target_side'] ?? 'total');
        $count = match ($side) {
            'home' => $cards['home'] ?? null,
            'away' => $cards['away'] ?? null,
            default => $cards['total'] ?? null,
        };

        if ($count === null) {
            return null;
        }

        $over = (int) $count > $line;

        return $key === 'yellow_cards_under'
            ? ($over ? 'lost' : 'won')
            : ($over ? 'won' : 'lost');
    }

    /**
     * @param array<string, mixed> $event
     * @param array<string, mixed> $result
     */
    private function settleScorer(string $key, array $event, array $result): ?string
    {
        $scorers = $result['scorers'] ?? null;
        $player = trim((string) ($event['joueur'] ?? ''));

        if (! is_array($scorers) || $player === '') {
            return null;
        }

        $matches = 0;
        $isFirst = false;

        foreach ($scorers as $index => $scorerName) {
            if ($this->samePlayer($player, (string) $scorerName)) {
                $matches++;
                if ($index === 0) {
                    $isFirst = true;
                }
            }
        }

        return match ($key) {
            'first_scorer' => $isFirst ? 'won' : 'lost',
            'brace' => $matches >= 2 ? 'won' : 'lost',
            default => $matches >= 1 ? 'won' : 'lost',
        };
    }

    private function samePlayer(string $expected, string $actual): bool
    {
        $norm = function (string $name): string {
            $s = mb_strtolower(trim($name));
            $s = str_replace(
                ['é', 'è', 'ê', 'ë', 'à', 'â', 'ä', 'ü', 'ö', 'ô', 'ñ', 'ç', 'í', 'î', 'ó', 'ú', 'ý', 'ž', 'š', 'č', 'ć', 'ł', 'ø'],
                ['e', 'e', 'e', 'e', 'a', 'a', 'a', 'u', 'o', 'o', 'n', 'c', 'i', 'i', 'o', 'u', 'y', 'z', 's', 'c', 'c', 'l', 'o'],
                $s,
            );
            $s = preg_replace('/[^a-z\s]/', ' ', $s) ?? '';

            return trim(preg_replace('/\s+/', ' ', $s) ?? '');
        };

        $a = $norm($expected);
        $b = $norm($actual);

        if ($a === '' || $b === '') {
            return false;
        }

        if ($a === $b || str_contains($a, $b) || str_contains($b, $a)) {
            return true;
        }

        $partsA = explode(' ', $a);
        $partsB = explode(' ', $b);
        $lastA = end($partsA);
        $lastB = end($partsB);

        return strlen((string) $lastA) >= 4 && $lastA === $lastB;
    }

    /**
     * Handicap (basket, handball) : la ligne est ajoutée au score de l'équipe choisie ; égalité
     * exacte (remboursement) laissée à l'admin.
     */
    private function settleSpread(string $key, int $home, int $away, ?float $line): ?string
    {
        if ($line === null) {
            return null;
        }

        $margin = $key === 'spread_home' ? $home + $line - $away : $away + $line - $home;

        if (abs($margin) < 0.001) {
            return null;
        }

        return $margin > 0 ? 'won' : 'lost';
    }

    private function settleTotal(string $key, int $total, ?float $line): ?string
    {
        // On ne règle que les lignes classiques en x.5 : pas d'ambiguïté de remboursement (push).
        if ($line === null || abs(($line - floor($line)) - 0.5) > 0.001) {
            return null;
        }

        $over = $total > $line;

        return $key === 'over'
            ? ($over ? 'won' : 'lost')
            : ($over ? 'lost' : 'won');
    }
}
