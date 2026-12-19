<?php

namespace App\Services;

use App\Models\AppSetting;
use App\Support\AiProvider;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Génération et contrôle qualité des 3 marchés spécialisés (prompt du fondateur) :
 *  - Module A : Grosses cotes (combinés Équilibré ~30 [27–35], Ambitieux ~50 [45–56], Très risqué ~60 [55–68])
 *  - Module B : Cartons jaunes (cote cible ~2,00 [1,80–2,30], valeur positive)
 *  - Module C : Buteurs (buteur à tout moment 1,70–3,50, premier buteur, doublé, valeur positive)
 *
 * Règle absolue : aucune statistique, composition, blessure, arbitre ni cote n'est inventée.
 * Le serveur vérifie systématiquement le produit des cotes, la probabilité globale, l'absence de
 * doublons/corrélations sur un même match, les fourchettes de cotes et la valeur positive.
 */
class SpecialMarketsGenerator
{
    public const LEVEL_GROSSES_COTES = 'GrossesCotes';

    public const LEVEL_CARTONS = 'Cartons';

    public const LEVEL_BUTEURS = 'Buteurs';

    public const LEVELS = [
        self::LEVEL_GROSSES_COTES,
        self::LEVEL_CARTONS,
        self::LEVEL_BUTEURS,
    ];

    public const DISCLAIMER = 'Les paris comportent un risque de perte. Les cotes élevées ont une faible probabilité de réussite. Jouez de manière responsable, réservé aux personnes majeures (18+).';

    // Stratégie Option A (petites cotes ultra-sûres validées par les statistiques) :
    // on bannit les cotes risquées > 1,42 et on empile uniquement des choix très probables (≥ 72 %).
    public const MIN_SELECTION_ODD = 1.08;

    public const MAX_SELECTION_ODD = 1.42;

    public const MIN_SELECTIONS = 7;

    public const MAX_SELECTIONS = 20;

    public const MIN_SAFE_PROBABILITY = 0.72;

    public const MIN_MARKET_PROBABILITY = 0.70;

    public const MAX_MODEL_DISAGREEMENT = 0.10;

    public const CARTON_MIN_ODD = 1.80;

    public const CARTON_MAX_ODD = 2.30;

    public const BUTEUR_MIN_ODD = 1.50;

    public const BUTEUR_HIGH_RISK_ODD = 3.50;

    /**
     * Paliers Option A (construits exclusivement à partir de petites cotes sûres 1,08–1,42).
     *
     * @var array<string, array{label: string, target: int, min: float, max: float, min_legs: int, max_legs: int, min_prob: float, default_risk: string}>
     */
    public const TIERS = [
        'equilibre' => [
            'label' => 'Équilibré',
            'target' => 15,
            'min' => 11.5,
            'max' => 19.0,
            'min_legs' => 7,
            'max_legs' => 13,
            'min_prob' => 0.76,
            'default_risk' => 'eleve',
        ],
        'ambitieux' => [
            'label' => 'Ambitieux',
            'target' => 30,
            'min' => 24.0,
            'max' => 36.0,
            'min_legs' => 10,
            'max_legs' => 16,
            'min_prob' => 0.74,
            'default_risk' => 'eleve',
        ],
        'tres_risque' => [
            'label' => 'Gros coup',
            'target' => 52,
            'min' => 44.0,
            'max' => 62.0,
            'min_legs' => 13,
            'max_legs' => 20,
            'min_prob' => 0.72,
            'default_risk' => 'tres_eleve',
        ],
    ];

    public function __construct(private readonly ValueAnalyzer $analyzer)
    {
    }

    /**
     * Construit le dossier {{DONNEES}} uniquement à partir des données réelles collectées.
     * Les éléments absents des APIs sont explicitement signalés « donnée non disponible ».
     *
     * @param array<int, array<string, mixed>> $fixtures
     * @return array{date: string, championnats: array<int, string>, matchs: array<int, array<string, mixed>>, donnees_manquantes_globales: array<int, string>}
     */
    public function buildDossier(array $fixtures, Carbon $date): array
    {
        $leagues = [];
        $items = [];

        foreach ($fixtures as $fixture) {
            $competition = trim((string) ($fixture['competition'] ?? 'Football'));
            $leagues[$competition] = true;
            $data = $fixture['data'] ?? [];
            $standings = $data['standings'] ?? null;
            $form = $data['form'] ?? [];
            $details = $data['details'] ?? null;
            $expected = $this->analyzer->expectedGoals($data);

            $safeCandidates = $this->safeSelectionsForFixture($fixture);
            $selections = array_map(fn (array $c) => [
                'selection_key' => $c['selection_key'],
                'line' => $c['line'],
                'marche' => $c['marche'],
                'pronostic' => $c['pronostic'],
                'cote' => $c['cote'],
                'probabilite_marche' => round($c['prob_marche'] * 100, 1) . ' %',
                'probabilite_modele' => round($c['prob'] * 100, 1) . ' %',
                'probabilite_poisson' => $c['prob_poisson'] !== null ? round($c['prob_poisson'] * 100, 1) . ' %' : 'donnée non disponible',
                'score_securite' => round($c['safety_score'] * 100, 1),
                'valeur' => $c['valeur'],
            ], $safeCandidates);

            $scorers = $fixture['scorers'] ?? [];

            $items[] = [
                'fixture_id' => $fixture['id'] ?? null,
                'championnat' => $competition,
                'match' => (string) ($fixture['match'] ?? ''),
                'coup_envoi' => $fixture['kickoff'] ?? null,
                'classement' => $standings ?: 'donnée non disponible',
                'forme' => [
                    'domicile' => ! empty($form['home']) ? $form['home'] : 'donnée non disponible',
                    'exterieur' => ! empty($form['away']) ? $form['away'] : 'donnée non disponible',
                ],
                'buts_attendus_modele' => $expected ?: 'donnée non disponible',
                'meilleurs_buteurs_saison' => ! empty($scorers) ? $scorers : 'donnée non disponible',
                'arbitre' => $details['referee'] ?? 'donnée non disponible',
                'stade' => $details['venue'] ?? 'donnée non disponible',
                'meteo' => $details['weather'] ?? 'donnée non disponible',
                'actualites' => ! empty($details['news']) ? $details['news'] : 'donnée non disponible',
                'compositions_officielles' => 'donnée non disponible',
                'statistiques_cartons_arbitre' => 'donnée non disponible',
                'cotes_cartons' => 'estimation marché requise (fourchette 1,80 à 2,30 basée sur intensité et classement réels)',
                'cotes_buteurs' => ! empty($scorers)
                    ? 'estimation marché requise (fourchette 1,70 à 3,50 uniquement pour un joueur présent dans meilleurs_buteurs_saison)'
                    : 'donnée non disponible',
                'selections_sures_1_08_a_1_42' => $selections,
            ];
        }

        return [
            'date' => $date->toDateString(),
            'championnats' => array_keys($leagues),
            'matchs' => $items,
            'donnees_manquantes_globales' => [
                'Compositions officielles : non confirmées avant le coup d’envoi (baisser la confiance sur tout pari joueur et indiquer composition_confirmee=false).',
                'Statistiques individuelles d’arbitre : utiliser le classement, l’équilibre des cotes 1N2, la forme et l’enjeu réel pour cibler 2 à 3 paris Cartons jaunes (cote indicative 1,85 à 2,25).',
                'Buteurs : utiliser EXCLUSIVEMENT les joueurs réels fournis dans meilleurs_buteurs_saison avec les buts attendus du modèle (cote indicative 1,70 à 3,50, jamais un joueur hors liste).',
                'Grosses cotes (Option A) : utiliser EXCLUSIVEMENT les petites cotes ultra-sûres de selections_sures_1_08_a_1_42 (1,08 à 1,42, probabilité ≥ 72 %, validées par statistiques réelles), 1 sélection max par match, pour bâtir Équilibré (~15 : 11,5–19), Ambitieux (~30 : 24–36) et Gros coup (~52 : 44–62).',
            ],
        ];
    }

    /**
     * Interroge l'IA (DeepSeek ou OpenRouter selon AiProvider) avec le prompt exact du fondateur.
     *
     * @param array<string, mixed> $dossier
     * @return array<string, mixed>|null
     */
    public function askAi(string $apiKey, array $dossier, string $targetOdds = '15 (equilibre: 11.5-19), 30 (ambitieux: 24-36), 52 (tres_risque / Gros coup: 44-62)', int $count = 3): ?array
    {
        $template = trim((string) AppSetting::value('ai_special_markets_instructions'));

        if ($template === '') {
            return null;
        }

        $prompt = strtr($template, [
            '{{DATE}}' => (string) ($dossier['date'] ?? now()->toDateString()),
            '{{CHAMPIONNATS}}' => implode(', ', $dossier['championnats'] ?? []) ?: 'donnée non disponible',
            '{{DONNEES}}' => json_encode($dossier, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?: '{}',
            '{{COTE_CIBLE}}' => $targetOdds,
            '{{NOMBRE}}' => (string) $count,
        ]);

        $model = AiProvider::model(AppSetting::value('openrouter_model') ?: AiPronosticGenerator::DEFAULT_MODEL);

        $headers = AiProvider::isDeepSeek()
            ? []
            : [
                'HTTP-Referer' => (string) config('app.url'),
                'X-Title' => 'BIG BOSS',
            ];

        try {
            $response = Http::asJson()
                ->acceptJson()
                ->withToken($apiKey)
                ->withHeaders($headers)
                ->timeout(90)
                ->post(AiProvider::endpoint(), [
                    'model' => $model,
                    'temperature' => 0.2,
                    'response_format' => ['type' => 'json_object'],
                    'messages' => [
                        ['role' => 'system', 'content' => 'Réponds uniquement en JSON valide respectant exactement le schéma demandé, sans aucun texte hors JSON.'],
                        ['role' => 'user', 'content' => $prompt],
                    ],
                ]);

            if (! $response->successful()) {
                Log::warning('Marchés spécialisés : appel IA en échec.', [
                    'status' => $response->status(),
                    'body' => mb_strimwidth($response->body(), 0, 500, '…'),
                ]);

                return null;
            }

            $content = (string) ($response->json('choices.0.message.content') ?? '');

            return $this->decodeJson($content);
        } catch (Throwable $exception) {
            Log::warning('Marchés spécialisés : exception lors de l’appel IA.', ['error' => $exception->getMessage()]);

            return null;
        }
    }

    /**
     * Contrôle qualité strict côté serveur : vérifie cotes, produits, non-corrélation, valeur
     * positive et règles de confiance. Rejette toute entrée incohérente ou inventée.
     *
     * @param array<string, mixed> $payload
     * @param array<int, array<string, mixed>> $fixtures
     * @return array{combines: array<int, array<string, mixed>>, cartons_jaunes: array<int, array<string, mixed>>, buteurs: array<int, array<string, mixed>>, matchs_ecartes: array<int, array<string, string>>, avertissement: string}
     */
    public function validateAndNormalize(array $payload, array $fixtures = []): array
    {
        $fixtureIndex = $this->indexFixtures($fixtures);
        $combines = [];
        $seenTiers = [];

        foreach ($payload['combines'] ?? [] as $raw) {
            if (! is_array($raw)) {
                continue;
            }

            $normalized = $this->validateCombine($raw, $fixtureIndex);

            if ($normalized !== null && ! isset($seenTiers[$normalized['tier']])) {
                $seenTiers[$normalized['tier']] = true;
                $combines[] = $normalized;
            }
        }

        $cartons = [];
        foreach ($payload['cartons_jaunes'] ?? [] as $raw) {
            if (! is_array($raw)) {
                continue;
            }

            $normalized = $this->validateCarton($raw, $fixtureIndex);

            if ($normalized !== null) {
                $cartons[] = $normalized;
            }
        }

        $buteurs = [];
        foreach ($payload['buteurs'] ?? [] as $raw) {
            if (! is_array($raw)) {
                continue;
            }

            $normalized = $this->validateButeur($raw, $fixtureIndex);

            if ($normalized !== null) {
                $buteurs[] = $normalized;
            }
        }

        $ecartes = [];
        foreach ($payload['matchs_ecartes'] ?? [] as $raw) {
            if (! is_array($raw) || empty($raw['match'])) {
                continue;
            }

            $ecartes[] = [
                'match' => trim((string) $raw['match']),
                'raison' => trim((string) ($raw['raison'] ?? 'Données insuffisantes')),
            ];
        }

        return [
            'combines' => $combines,
            'cartons_jaunes' => $cartons,
            'buteurs' => $buteurs,
            'matchs_ecartes' => $ecartes,
            'avertissement' => trim((string) ($payload['avertissement'] ?? '')) ?: self::DISCLAIMER,
        ];
    }

    /**
     * Construction statistique serveur (Option A) : combine EXCLUSIVEMENT des petites cotes très sûres
     * (1,08 à 1,42, probabilité ≥ 72 %, double convergence marché + modèle Poisson/forme/classement),
     * 1 sélection max par match, triées par fiabilité statistique d'abord (jamais par hasard).
     *
     * @param array<int, array<string, mixed>> $fixtures
     * @param array<int, string> $skipTiers
     * @return array<int, array<string, mixed>>
     */
    public function buildServerCombines(array $fixtures, array $skipTiers = []): array
    {
        $byMatch = [];

        foreach ($fixtures as $fixture) {
            $matchKey = $this->normalizeMatch((string) ($fixture['match'] ?? ''));
            if ($matchKey === '') {
                continue;
            }

            $options = $this->safeSelectionsForFixture($fixture);
            if ($options !== []) {
                $byMatch[$matchKey] = $options;
            }
        }

        if (count($byMatch) < self::MIN_SELECTIONS) {
            return [];
        }

        $built = [];
        foreach (self::TIERS as $tier => $spec) {
            if (in_array($tier, $skipTiers, true)) {
                continue;
            }

            $picked = $this->searchTierCombo($byMatch, $spec);

            if ($picked === null) {
                continue;
            }

            $totalOdd = round(array_reduce($picked, fn ($carry, $s) => $carry * $s['cote'], 1.0), 2);
            $globalProb = round(array_reduce($picked, fn ($carry, $s) => $carry * $s['prob'], 1.0) * 100, 1);
            $avgLegProb = round(array_sum(array_column($picked, 'probabilite_estimee')) / max(1, count($picked)));

            $built[] = [
                'tier' => $tier,
                'tier_label' => $spec['label'],
                'cote_totale' => $totalOdd,
                'probabilite_globale' => max(0.5, $globalProb),
                'risque' => $spec['default_risk'],
                'selections' => array_map(fn ($s) => [
                    'fixture_id' => $s['fixture_id'],
                    'league_id' => $s['league_id'] ?? null,
                    'event_id' => $s['event_id'],
                    'sport' => $s['sport'],
                    'competition' => $s['championnat'],
                    'match' => $s['match'],
                    'home' => $s['home'],
                    'away' => $s['away'],
                    'kickoff' => $s['kickoff'],
                    'kickoff_at' => $s['kickoff_at'],
                    'selection_key' => $s['selection_key'],
                    'line' => $s['line'],
                    'marche' => $s['marche'],
                    'pronostic' => $s['pronostic'],
                    'cote' => $s['cote'],
                    'probabilite' => $s['probabilite_estimee'],
                    'justification' => $s['justification'],
                ], $picked),
                'points_de_vigilance' => sprintf(
                    'Combiné %s (%d petites cotes sûres · fiabilité moyenne %d %% par sélection · cote totale %.2f · probabilité globale %.1f %%). Misez raisonnablement.',
                    mb_strtolower($spec['label']),
                    count($picked),
                    (int) $avgLegProb,
                    $totalOdd,
                    max(0.5, $globalProb),
                ),
            ];
        }

        return $built;
    }

    /**
     * Filtre et classe les petites cotes statistiquement les plus sûres d'un match (1,08 à 1,42).
     * Exige un consensus marché ≥ 70 %, une probabilité globale ≥ 72 % et aucune contradiction
     * entre les modèles statistiques (Poisson / Highlightly) et le marché.
     *
     * @param array<string, mixed> $fixture
     * @return array<int, array<string, mixed>>
     */
    private function safeSelectionsForFixture(array $fixture): array
    {
        $analysis = $this->analyzer->analyseFixture($fixture);
        $data = $fixture['data'] ?? [];
        $standings = $data['standings'] ?? null;
        $form = $data['form'] ?? [];
        $expected = $analysis['expected'] ?? null;
        $options = [];

        foreach ($analysis['selections'] ?? [] as $sel) {
            $key = (string) ($sel['selection_key'] ?? '');
            $odd = round((float) ($sel['cote'] ?? 0), 2);

            if ($key === 'draw' || $odd < self::MIN_SELECTION_ODD || $odd > self::MAX_SELECTION_ODD) {
                continue;
            }

            $prob = $sel['probabilite'] !== null ? (float) $sel['probabilite'] : null;
            $marketProb = $sel['prob_marche'] !== null ? (float) $sel['prob_marche'] : null;
            $poissonProb = $sel['prob_poisson'] !== null ? (float) $sel['prob_poisson'] : null;
            $highlightlyProb = $sel['prob_highlightly'] !== null ? (float) $sel['prob_highlightly'] : null;
            $bookmakers = (int) ($sel['bookmakers'] ?? 1);
            $valeur = $sel['valeur'] !== null ? (float) $sel['valeur'] : -0.10;

            if ($prob === null || $marketProb === null) {
                continue;
            }

            if ($marketProb < self::MIN_MARKET_PROBABILITY || $prob < self::MIN_SAFE_PROBABILITY) {
                continue;
            }

            // Exige un vrai appui statistique (Poisson ou Highlightly) OU un fort consensus bookmakers (≥ 4 bookmakers, ≥ 78 %).
            $hasIndependentModel = $poissonProb !== null || $highlightlyProb !== null;
            if (! $hasIndependentModel && ($bookmakers < 4 || $marketProb < 0.78)) {
                continue;
            }

            // Rejette toute sélection où le modèle statistique contredit le marché (> 10 points en dessous).
            if ($poissonProb !== null && ($marketProb - $poissonProb) > self::MAX_MODEL_DISAGREEMENT) {
                continue;
            }
            if ($highlightlyProb !== null && ($marketProb - $highlightlyProb) > self::MAX_MODEL_DISAGREEMENT) {
                continue;
            }

            // Rejette les cotes trop mal payées (pièges à grosse marge bookmaker).
            if ($valeur < -0.09) {
                continue;
            }

            // Score de sécurité statistique (priorité absolue à la fiabilité réelle).
            $safety = $prob;
            $statsReasons = [];

            if ($poissonProb !== null && $poissonProb >= $marketProb - 0.03) {
                $safety += 0.03;
                $statsReasons[] = sprintf('Poisson %d %%', (int) round($poissonProb * 100));
            } elseif ($poissonProb !== null) {
                $statsReasons[] = sprintf('Poisson %d %%', (int) round($poissonProb * 100));
            }

            if ($highlightlyProb !== null && $highlightlyProb >= $marketProb - 0.03) {
                $safety += 0.025;
            }

            if ($bookmakers >= 5) {
                $safety += 0.015;
            }

            // Bonus marchés défensifs / à marge d'erreur (Double Chance, +1,5 buts, -3,5/-4,5 buts).
            $line = $sel['line'] !== null ? (float) $sel['line'] : null;
            $isLowVarianceMarket = in_array($key, ['home_draw', 'draw_away'], true)
                || ($key === 'over' && $line !== null && $line <= 1.55)
                || ($key === 'under' && $line !== null && $line >= 3.45);
            if ($isLowVarianceMarket) {
                $safety += 0.025;
            }

            // Vérification classement & forme récente pour les marchés liés à une équipe.
            $homePos = (int) ($standings['home']['position'] ?? 0);
            $awayPos = (int) ($standings['away']['position'] ?? 0);
            if ($homePos > 0 && $awayPos > 0) {
                if (in_array($key, ['home', 'home_draw'], true) && $homePos + 4 <= $awayPos) {
                    $safety += 0.025;
                    $statsReasons[] = sprintf('classement %de vs %de', $homePos, $awayPos);
                } elseif (in_array($key, ['away', 'draw_away'], true) && $awayPos + 4 <= $homePos) {
                    $safety += 0.025;
                    $statsReasons[] = sprintf('classement %de vs %de', $awayPos, $homePos);
                }
            }

            $formBonus = $this->formAlignmentBonus($key, $form);
            $safety += $formBonus;
            if ($formBonus > 0) {
                $statsReasons[] = 'forme récente favorable';
            }

            if ($expected !== null && in_array($key, ['over', 'under'], true)) {
                $totalXg = round((float) $expected['home'] + (float) $expected['away'], 2);
                $statsReasons[] = sprintf('%.2f buts attendus', $totalXg);
            }

            $label = trim((string) ($sel['pronostic'] ?? '')) ?: $this->selectionLabel($sel, $fixture);
            $probPct = (int) round(min(0.94, $prob) * 100);
            $marketPct = (int) round(min(0.95, $marketProb) * 100);
            $reasonSuffix = $statsReasons !== [] ? ' (' . implode(', ', array_slice($statsReasons, 0, 3)) . ')' : '';

            $options[] = [
                'fixture_id' => $sel['fixture_id'] ?? ($fixture['id'] ?? null),
                'league_id' => $sel['league_id'] ?? ($fixture['league_id'] ?? null),
                'event_id' => $sel['event_id'] ?? ($fixture['event_id'] ?? null),
                'sport' => $sel['sport'] ?? ($fixture['sport'] ?? 'football'),
                'championnat' => (string) ($sel['competition'] ?? ($fixture['competition'] ?? 'Football')),
                'match' => (string) ($sel['match'] ?? ($fixture['match'] ?? '')),
                'home' => (string) ($sel['home'] ?? ($fixture['home'] ?? '')),
                'away' => (string) ($sel['away'] ?? ($fixture['away'] ?? '')),
                'kickoff' => $sel['kickoff'] ?? ($fixture['kickoff'] ?? null),
                'kickoff_at' => $sel['kickoff_at'] ?? ($fixture['kickoff_at'] ?? null),
                'selection_key' => $key,
                'line' => $line,
                'marche' => $this->marketLabel($key),
                'pronostic' => $label,
                'cote' => $odd,
                'prob' => min(0.94, $prob),
                'prob_marche' => $marketProb,
                'prob_poisson' => $poissonProb,
                'valeur' => round($valeur, 3),
                'safety_score' => round($safety, 4),
                'probabilite_estimee' => $probPct,
                'justification' => sprintf(
                    '%s — petite cote solide %.2f · Marché %d %% · Modèle %d %%%s.',
                    $label,
                    $odd,
                    $marketPct,
                    $probPct,
                    $reasonSuffix,
                ),
            ];
        }

        usort($options, fn ($a, $b) => ($b['safety_score'] <=> $a['safety_score']) ?: ($b['prob'] <=> $a['prob']));

        return $options;
    }

    /**
     * Petit bonus de sécurité si les 5 derniers matchs réels (gf/ga) confirment la sélection.
     *
     * @param array<string, mixed> $form
     */
    private function formAlignmentBonus(string $key, array $form): float
    {
        $tally = static function (mixed $games): array {
            if (! is_array($games) || $games === []) {
                return ['played' => 0, 'wins' => 0, 'losses' => 0];
            }
            $wins = 0;
            $losses = 0;
            $played = 0;
            foreach ($games as $g) {
                if (! is_array($g) || ! isset($g['gf'], $g['ga'])) {
                    continue;
                }
                $played++;
                if ((int) $g['gf'] > (int) $g['ga']) {
                    $wins++;
                } elseif ((int) $g['gf'] < (int) $g['ga']) {
                    $losses++;
                }
            }

            return ['played' => $played, 'wins' => $wins, 'losses' => $losses];
        };

        $home = $tally($form['home'] ?? null);
        $away = $tally($form['away'] ?? null);

        if (in_array($key, ['home', 'home_draw'], true) && $home['played'] >= 3 && $home['wins'] >= 3 && $home['losses'] <= 1) {
            return 0.025;
        }

        if (in_array($key, ['away', 'draw_away'], true) && $away['played'] >= 3 && $away['wins'] >= 3 && $away['losses'] <= 1) {
            return 0.025;
        }

        return 0.0;
    }

    /**
     * Construction analytique de secours pour le module Cartons jaunes lorsque l'IA ne renvoie
     * pas assez de sélections validées : sélectionne les 2 à 3 affiches les plus intenses du jour
     * (équilibre des cotes 1N2, proximité au classement / enjeu, forme) avec une cote cible
     * indicative comprise entre 1,85 et 2,25.
     *
     * @param array<int, array<string, mixed>> $fixtures
     * @param array<int, string> $skipMatches
     * @return array<int, array<string, mixed>>
     */
    public function buildServerCartons(array $fixtures, array $skipMatches = [], int $limit = 3): array
    {
        $skip = array_flip(array_map(fn ($m) => mb_strtolower(trim((string) $m)), $skipMatches));
        $scored = [];

        foreach ($fixtures as $fixture) {
            $match = trim((string) ($fixture['match'] ?? ''));
            if ($match === '' || isset($skip[mb_strtolower($match)])) {
                continue;
            }

            $home = trim((string) ($fixture['home'] ?? ''));
            $away = trim((string) ($fixture['away'] ?? ''));
            $data = $fixture['data'] ?? [];
            $standings = $data['standings'] ?? null;
            $details = $data['details'] ?? null;

            $homeOdd = null;
            $awayOdd = null;
            foreach ($fixture['selections'] ?? [] as $sel) {
                if (($sel['key'] ?? '') === 'home') {
                    $homeOdd = (float) ($sel['cote'] ?? 0);
                } elseif (($sel['key'] ?? '') === 'away') {
                    $awayOdd = (float) ($sel['cote'] ?? 0);
                }
            }

            $intensity = 0.0;
            $reasons = [];

            // Match serré aux cotes 1N2 => davantage de duels et de fautes tactiques.
            if ($homeOdd && $awayOdd) {
                $ratio = max($homeOdd, $awayOdd) / max(1.01, min($homeOdd, $awayOdd));
                if ($ratio <= 1.65) {
                    $intensity += 3.0;
                    $reasons[] = sprintf('affiche très équilibrée (cotes %.2f / %.2f)', $homeOdd, $awayOdd);
                } elseif ($ratio <= 2.30) {
                    $intensity += 1.8;
                    $reasons[] = sprintf('rapport de force disputé (cotes %.2f / %.2f)', $homeOdd, $awayOdd);
                } else {
                    $intensity += 0.6;
                }
            }

            // Enjeu au classement (proximité ou lutte maintien / podium).
            $homePos = (int) ($standings['home']['position'] ?? 0);
            $awayPos = (int) ($standings['away']['position'] ?? 0);
            $teamsCount = (int) ($standings['teams'] ?? 0);
            if ($homePos > 0 && $awayPos > 0) {
                $posGap = abs($homePos - $awayPos);
                if ($posGap <= 4) {
                    $intensity += 2.2;
                    $reasons[] = sprintf('confrontation directe au classement (%de vs %de)', $homePos, $awayPos);
                }
                if ($homePos <= 5 && $awayPos <= 5) {
                    $intensity += 1.5;
                    $reasons[] = 'choc de haut de tableau à fort enjeu';
                } elseif ($teamsCount >= 12 && ($homePos >= $teamsCount - 4 || $awayPos >= $teamsCount - 4)) {
                    $intensity += 1.5;
                    $reasons[] = 'match sous pression pour le maintien';
                }
            }

            // Compétitions à élimination directe / coupes européennes.
            $competition = trim((string) ($fixture['competition'] ?? 'Football'));
            if (preg_match('/champions|europa|conference|cup|coupe|copa|libertadores/i', $competition)) {
                $intensity += 1.2;
                $reasons[] = 'intensité élevée en compétition européenne / coupe';
            }

            // Choix du marché cartons selon le profil du match.
            if ($intensity >= 4.2) {
                $pronostic = "Plus de 4,5 cartons jaunes dans le match ({$match})";
                $odd = 2.05;
                $probPct = 53;
                $selectionKey = 'yellow_cards_over';
                $line = 4.5;
                $targetSide = 'total';
            } elseif ($homeOdd && $awayOdd && $awayOdd > $homeOdd * 1.45 && $away !== '') {
                $pronostic = "Plus de 2,5 cartons jaunes pour {$away}";
                $odd = 1.95;
                $probPct = 55;
                $selectionKey = 'team_yellow_cards_over';
                $line = 2.5;
                $targetSide = 'away';
            } else {
                $pronostic = "Plus de 3,5 cartons jaunes dans le match ({$match})";
                $odd = 1.90;
                $probPct = 56;
                $selectionKey = 'yellow_cards_over';
                $line = 3.5;
                $targetSide = 'total';
            }

            $value = round((($probPct / 100) * $odd) - 1, 3);
            $referee = trim((string) ($details['referee'] ?? ''));
            $refNote = $referee !== '' ? " Arbitre désigné : {$referee}." : ' Statistiques arbitre non disponibles : confiance prudente.';
            $reasonText = $reasons !== [] ? implode(', ', $reasons) : 'duel engagé d’après le profil des deux équipes';

            $scored[] = [
                'score' => $intensity,
                'pick' => [
                    'fixture_id' => $fixture['id'] ?? null,
                    'league_id' => $fixture['league_id'] ?? null,
                    'selection_key' => $selectionKey,
                    'line' => $line,
                    'target_side' => $targetSide,
                    'match' => $match,
                    'competition' => $competition,
                    'home' => $home,
                    'away' => $away,
                    'kickoff' => $fixture['kickoff'] ?? null,
                    'kickoff_at' => $fixture['kickoff_at'] ?? null,
                    'pronostic' => $pronostic,
                    'cote' => $odd,
                    'probabilite' => $probPct,
                    'valeur' => max(0.02, $value),
                    'confiance' => $intensity >= 4.0 ? 'moyenne' : 'faible',
                    'justification' => mb_strimwidth(
                        ucfirst($reasonText) . ". Cote indicative marché (~{$odd}).{$refNote}",
                        0,
                        500,
                        '…',
                    ),
                ],
            ];
        }

        usort($scored, fn ($a, $b) => $b['score'] <=> $a['score']);

        return array_map(fn ($row) => $row['pick'], array_slice($scored, 0, max(0, $limit)));
    }

    /**
     * Construction analytique de secours pour le module Buteurs à partir des VRAIS meilleurs
     * buteurs officiels (football-data.org) et des buts attendus Poisson de chaque équipe.
     * Aucun nom de joueur n'est jamais inventé.
     *
     * @param array<int, array<string, mixed>> $fixtures
     * @param array<int, string> $skipKeys
     * @return array<int, array<string, mixed>>
     */
    public function buildServerButeurs(array $fixtures, array $skipKeys = [], int $limit = 3): array
    {
        $skip = array_flip(array_map(fn ($k) => mb_strtolower(trim((string) $k)), $skipKeys));
        $candidates = [];

        foreach ($fixtures as $fixture) {
            $match = trim((string) ($fixture['match'] ?? ''));
            $scorers = $fixture['scorers'] ?? [];

            if ($match === '' || ! is_array($scorers) || $scorers === []) {
                continue;
            }

            $expected = $this->analyzer->expectedGoals($fixture['data'] ?? []) ?? ['home' => 1.35, 'away' => 1.15];

            // On retient le meilleur profil buteur du match (1 buteur max par match pour diversifier).
            $bestForMatch = null;
            foreach ($scorers as $scorer) {
                $player = trim((string) ($scorer['player'] ?? ''));
                $side = (string) ($scorer['side'] ?? 'home');
                $goals = (int) ($scorer['goals'] ?? 0);
                $penalties = (int) ($scorer['penalties'] ?? 0);
                $played = max(1, (int) ($scorer['played_matches'] ?? 1));
                $team = trim((string) ($scorer['team'] ?? ($side === 'away' ? ($fixture['away'] ?? '') : ($fixture['home'] ?? ''))));

                if ($player === '' || $goals < 2) {
                    continue;
                }

                $pairKey = mb_strtolower($match . '|' . $player);
                if (isset($skip[$pairKey])) {
                    continue;
                }

                $teamLambda = max(0.85, (float) ($expected[$side] ?? 1.25));
                $goalsPerMatch = $goals / $played;

                // Estimation Poisson du joueur : cadence réelle pondérée par les xG attendus de l'équipe.
                $playerLambda = min(0.92, max(0.28, $goalsPerMatch * 0.65 + $teamLambda * 0.22 + ($penalties > 0 ? 0.08 : 0.0)));
                $prob = 1 - exp(-$playerLambda);
                $prob = max(0.32, min(0.58, $prob));
                $probPct = (int) round($prob * 100);

                // Cote indicative réaliste de marché (1,75 à 3,30) offrant une légère valeur positive.
                $odd = round(min(3.30, max(1.75, (1.06 / $prob))), 2);
                $value = round((($probPct / 100) * $odd) - 1, 3);
                if ($value <= 0) {
                    $odd = round(min(3.40, (1.05 / ($probPct / 100))), 2);
                    $value = round((($probPct / 100) * $odd) - 1, 3);
                }

                $score = $goalsPerMatch * 2.0 + $teamLambda * 0.9 + ($penalties > 0 ? 0.35 : 0.0);
                $penText = $penalties > 0 ? " (dont {$penalties} penalty" . ($penalties > 1 ? 's' : '') . ')' : '';

                $pick = [
                    'fixture_id' => $fixture['id'] ?? null,
                    'league_id' => $fixture['league_id'] ?? null,
                    'selection_key' => 'anytime_scorer',
                    'match' => $match,
                    'competition' => (string) ($fixture['competition'] ?? 'Football'),
                    'home' => (string) ($fixture['home'] ?? ''),
                    'away' => (string) ($fixture['away'] ?? ''),
                    'kickoff' => $fixture['kickoff'] ?? null,
                    'kickoff_at' => $fixture['kickoff_at'] ?? null,
                    'joueur' => $player,
                    'marche' => 'Buteur à tout moment',
                    'pronostic' => "{$player} ({$team}) — Buteur à tout moment",
                    'cote' => $odd,
                    'probabilite' => $probPct,
                    'valeur' => max(0.02, $value),
                    'confiance' => 'moyenne',
                    'composition_confirmee' => false,
                    'justification' => mb_strimwidth(
                        sprintf(
                            '%s (%s) totalise %d buts en %d matchs cette saison%s (%.2f but/match). Le modèle attend %.2f but pour %s. Cote indicative (~%.2f) — vérifier la titularisation 30 min avant le coup d’envoi.',
                            $player,
                            $team,
                            $goals,
                            $played,
                            $penText,
                            $goalsPerMatch,
                            $teamLambda,
                            $team,
                            $odd,
                        ),
                        0,
                        500,
                        '…',
                    ),
                ];

                if ($bestForMatch === null || $score > $bestForMatch['score']) {
                    $bestForMatch = ['score' => $score, 'pick' => $pick];
                }
            }

            if ($bestForMatch !== null) {
                $candidates[] = $bestForMatch;
            }
        }

        usort($candidates, fn ($a, $b) => $b['score'] <=> $a['score']);

        return array_map(fn ($row) => $row['pick'], array_slice($candidates, 0, max(0, $limit)));
    }

    /**
     * Formatte l'analyse lisible affichée dans l'application pour un combiné Grosse cote.
     *
     * @param array<string, mixed> $combine
     */
    public function formatCombineAnalysis(array $combine, string $disclaimer = self::DISCLAIMER): string
    {
        $riskLabel = $combine['risque'] === 'tres_eleve' ? 'Très élevé' : 'Élevé';
        $lines = [
            sprintf(
                'BIG BOSS — Combiné Grosse cote (%s) · Cote totale %.2f · Probabilité globale estimée : %.1f %% · Risque : %s.',
                $combine['tier_label'],
                $combine['cote_totale'],
                $combine['probabilite_globale'],
                $riskLabel,
            ),
        ];

        if (! empty($combine['points_de_vigilance'])) {
            $lines[] = 'Points de vigilance : ' . $combine['points_de_vigilance'];
        }

        $lines[] = $disclaimer;

        return implode("\n\n", $lines);
    }

    /**
     * @param array<string, mixed> $raw
     * @param array<string, array<string, mixed>> $fixtureIndex
     * @return array<string, mixed>|null
     */
    private function validateCombine(array $raw, array $fixtureIndex): ?array
    {
        $tier = $this->normalizeTier((string) ($raw['niveau'] ?? ''));

        if ($tier === null) {
            return null;
        }

        $spec = self::TIERS[$tier];
        $selections = [];
        $usedMatches = [];

        foreach ($raw['selections'] ?? [] as $item) {
            if (! is_array($item)) {
                continue;
            }

            $match = trim((string) ($item['match'] ?? ''));
            $pronostic = trim((string) ($item['pronostic'] ?? ''));
            $odd = round($this->toFloat($item['cote'] ?? 0), 2);
            $matchKey = $this->normalizeMatch($match);

            if ($match === '' || $pronostic === '' || $odd < self::MIN_SELECTION_ODD || $odd > self::MAX_SELECTION_ODD) {
                continue;
            }

            // Règle anti-corrélation : une seule sélection par match.
            if (isset($usedMatches[$matchKey])) {
                continue;
            }

            $usedMatches[$matchKey] = true;
            $probPct = $this->parsePercent($item['probabilite_estimee'] ?? null) ?? (int) round(100 / $odd * 0.95);
            $probPct = max(15, min(94, $probPct));
            // En stratégie Option A, chaque sélection retenue doit être statistiquement solide (≥ 70 %).
            if ($probPct < 70) {
                continue;
            }

            $matched = $this->matchFixtureSelection($fixtureIndex[$matchKey] ?? null, $pronostic, $odd);
            // Refuse toute sélection qui ne correspond pas à un vrai match + marché connu (pas d'invention IA).
            if (empty($matched['selection_key']) || ($matched['selection_key'] ?? '') === 'draw') {
                continue;
            }
            $resolvedPronostic = $matched['pronostic'] ?? $pronostic;
            $resolvedMarche = trim((string) ($item['marche'] ?? '')) ?: ($matched['marche'] ?? '');

            $selections[] = [
                'fixture_id' => $matched['fixture_id'] ?? null,
                'league_id' => $matched['league_id'] ?? null,
                'event_id' => $matched['event_id'] ?? null,
                'sport' => $matched['sport'] ?? 'football',
                'competition' => trim((string) ($item['championnat'] ?? ($matched['competition'] ?? ''))),
                'match' => $matched['match'] ?? $match,
                'home' => $matched['home'] ?? '',
                'away' => $matched['away'] ?? '',
                'kickoff' => $matched['kickoff'] ?? null,
                'kickoff_at' => $matched['kickoff_at'] ?? null,
                'selection_key' => $matched['selection_key'] ?? null,
                'line' => $matched['line'] ?? null,
                'marche' => $resolvedMarche,
                'pronostic' => $resolvedPronostic,
                'cote' => $odd,
                'probabilite' => $probPct,
                'justification' => mb_strimwidth(trim((string) ($item['justification'] ?? '')), 0, 320, '…'),
            ];
        }

        if (count($selections) < $spec['min_legs'] || count($selections) > $spec['max_legs']) {
            return null;
        }

        // Recalcul serveur exact : le produit des cotes doit correspondre à la fourchette du palier.
        $totalOdd = round(array_reduce($selections, fn ($carry, $s) => $carry * $s['cote'], 1.0), 2);

        if ($totalOdd < $spec['min'] || $totalOdd > $spec['max']) {
            return null;
        }

        $globalProb = round(array_reduce($selections, fn ($carry, $s) => $carry * ($s['probabilite'] / 100), 1.0) * 100, 1);
        $risk = strtolower(trim((string) ($raw['risque'] ?? '')));
        // Un combiné grosse cote n'est JAMAIS classé en risque faible.
        $risk = in_array($risk, ['eleve', 'tres_eleve'], true) ? $risk : $spec['default_risk'];

        return [
            'tier' => $tier,
            'tier_label' => $spec['label'],
            'cote_totale' => $totalOdd,
            'probabilite_globale' => max(0.1, $globalProb),
            'risque' => $risk,
            'selections' => $selections,
            'points_de_vigilance' => mb_strimwidth(trim((string) ($raw['points_de_vigilance'] ?? '')), 0, 400, '…'),
        ];
    }

    /**
     * @param array<string, mixed> $raw
     * @param array<string, array<string, mixed>> $fixtureIndex
     * @return array<string, mixed>|null
     */
    private function validateCarton(array $raw, array $fixtureIndex): ?array
    {
        $match = trim((string) ($raw['match'] ?? ''));
        $pronostic = trim((string) ($raw['pronostic'] ?? ''));
        $justification = trim((string) ($raw['justification'] ?? ''));
        $odd = round($this->toFloat($raw['cote'] ?? 0), 2);
        $probPct = $this->parsePercent($raw['probabilite_estimee'] ?? null);

        if ($match === '' || $pronostic === '' || $justification === '' || $probPct === null) {
            return null;
        }

        if ($odd < self::CARTON_MIN_ODD || $odd > self::CARTON_MAX_ODD) {
            return null;
        }

        // Recalcul serveur de la valeur : seuls les paris à valeur positive sont retenus.
        $value = round((($probPct / 100) * $odd) - 1, 3);

        if ($value <= 0) {
            return null;
        }

        $fixture = $fixtureIndex[$this->normalizeMatch($match)] ?? null;
        [$selectionKey, $line, $targetSide] = $this->parseCartonMarket($pronostic, $fixture);

        return [
            'fixture_id' => $fixture['id'] ?? null,
            'league_id' => $fixture['league_id'] ?? null,
            'selection_key' => $selectionKey,
            'line' => $line,
            'target_side' => $targetSide,
            'match' => $fixture['match'] ?? $match,
            'competition' => $fixture['competition'] ?? '',
            'home' => $fixture['home'] ?? '',
            'away' => $fixture['away'] ?? '',
            'kickoff' => $fixture['kickoff'] ?? null,
            'kickoff_at' => $fixture['kickoff_at'] ?? null,
            'pronostic' => $pronostic,
            'cote' => $odd,
            'probabilite' => $probPct,
            'valeur' => $value,
            'confiance' => $this->normalizeConfidence((string) ($raw['confiance'] ?? 'moyenne')),
            'justification' => mb_strimwidth($justification, 0, 500, '…'),
        ];
    }

    /**
     * @param array<string, mixed> $raw
     * @param array<string, array<string, mixed>> $fixtureIndex
     * @return array<string, mixed>|null
     */
    private function validateButeur(array $raw, array $fixtureIndex): ?array
    {
        $match = trim((string) ($raw['match'] ?? ''));
        $joueur = trim((string) ($raw['joueur'] ?? ''));
        $marche = trim((string) ($raw['marche'] ?? 'Buteur à tout moment'));
        $justification = trim((string) ($raw['justification'] ?? ''));
        $odd = round($this->toFloat($raw['cote'] ?? 0), 2);
        $probPct = $this->parsePercent($raw['probabilite_estimee'] ?? null);

        if ($match === '' || $joueur === '' || $justification === '' || $probPct === null) {
            return null;
        }

        if ($odd < self::BUTEUR_MIN_ODD) {
            return null;
        }

        $value = round((($probPct / 100) * $odd) - 1, 3);

        if ($value <= 0) {
            return null;
        }

        $confirmed = (bool) ($raw['composition_confirmee'] ?? false);
        $confidence = $this->normalizeConfidence((string) ($raw['confiance'] ?? 'moyenne'));

        // Règle absolue #5 : si la composition n'est pas confirmée, baisser la confiance (jamais « elevee »).
        if (! $confirmed && $confidence === 'elevee') {
            $confidence = 'moyenne';
        }

        if ($odd > self::BUTEUR_HIGH_RISK_ODD && ! str_contains(mb_strtolower($justification), 'risque')) {
            $justification .= ' Cote supérieure à 3,50 : risque élevé.';
        }

        $fixture = $fixtureIndex[$this->normalizeMatch($match)] ?? null;
        $marcheLower = mb_strtolower($marche);
        $scorerKey = match (true) {
            str_contains($marcheLower, 'premier') || str_contains($marcheLower, '1er') => 'first_scorer',
            str_contains($marcheLower, 'doubl') => 'brace',
            default => 'anytime_scorer',
        };

        return [
            'fixture_id' => $fixture['id'] ?? null,
            'league_id' => $fixture['league_id'] ?? null,
            'selection_key' => $scorerKey,
            'match' => $fixture['match'] ?? $match,
            'competition' => $fixture['competition'] ?? '',
            'home' => $fixture['home'] ?? '',
            'away' => $fixture['away'] ?? '',
            'kickoff' => $fixture['kickoff'] ?? null,
            'kickoff_at' => $fixture['kickoff_at'] ?? null,
            'joueur' => $joueur,
            'marche' => $marche,
            'pronostic' => "{$joueur} — {$marche}",
            'cote' => $odd,
            'probabilite' => $probPct,
            'valeur' => $value,
            'confiance' => $confidence,
            'composition_confirmee' => $confirmed,
            'justification' => mb_strimwidth($justification, 0, 500, '…'),
        ];
    }

    /**
     * Assemble un combiné Option A en classant d'abord les matchs par score de sécurité statistique
     * (probabilité modèle + consensus marché + forme + classement), sans jamais choisir au hasard.
     *
     * @param array<string, array<int, array<string, mixed>>> $byMatch
     * @param array{label: string, target: int, min: float, max: float, min_legs: int, max_legs: int, min_prob: float, default_risk: string} $spec
     * @return array<int, array<string, mixed>>|null
     */
    private function searchTierCombo(array $byMatch, array $spec): ?array
    {
        $min = $spec['min'];
        $max = $spec['max'];
        $target = (float) $spec['target'];
        $minLegs = $spec['min_legs'];
        $maxLegs = $spec['max_legs'];
        $minProb = $spec['min_prob'];

        // Filtre les options répondant au seuil de fiabilité exigé par ce palier.
        $filteredByMatch = [];
        foreach ($byMatch as $matchKey => $options) {
            $safe = array_values(array_filter($options, fn (array $o) => (float) $o['prob'] >= $minProb));
            if ($safe !== []) {
                $filteredByMatch[$matchKey] = $safe;
            }
        }

        // Si le seuil strict du palier donne trop peu de matchs, on redescend au plancher sûr global (72 %).
        if (count($filteredByMatch) < $minLegs) {
            $filteredByMatch = $byMatch;
        }

        if (count($filteredByMatch) < $minLegs) {
            return null;
        }

        // Pour chaque match, on prend d'abord son pari statistiquement le plus sûr (index 0).
        $rankedMatches = [];
        foreach ($filteredByMatch as $matchKey => $options) {
            $rankedMatches[] = [
                'match_key' => $matchKey,
                'best' => $options[0],
                'options' => $options,
            ];
        }

        // Tri strict par sécurité statistique décroissante (jamais par proximité avec une grosse cote !).
        usort($rankedMatches, fn ($a, $b) => ($b['best']['safety_score'] <=> $a['best']['safety_score']) ?: ($b['best']['prob'] <=> $a['best']['prob']));

        $bestCombo = null;
        $bestComboScore = -INF;

        // Teste plusieurs stratégies d'assemblage sur le haut du classement de sécurité :
        // mode 0 = strictement les plus sûres d'abord ; mode 1 = léger équilibre sûreté/cote (sans quitter les choix ≥ 72 %).
        foreach ([0, 1] as $mode) {
            $selected = [];
            $usedKeys = [];
            $product = 1.0;

            foreach ($rankedMatches as $entry) {
                if (count($selected) >= $maxLegs) {
                    break;
                }

                // En mode 0 : choix #1 le plus sûr du match. En mode 1 : choix le plus sûr avec cote >= 1.22 s'il existe.
                $pick = $entry['best'];
                if ($mode === 1 && $pick['cote'] < 1.22) {
                    foreach ($entry['options'] as $opt) {
                        if ($opt['cote'] >= 1.22 && $opt['prob'] >= self::MIN_SAFE_PROBABILITY) {
                            $pick = $opt;
                            break;
                        }
                    }
                }

                $nextProduct = $product * $pick['cote'];

                // Si ajouter ce match dépasse le plafond mais qu'on est encore sous le min, on cherche une plus petite cote sûre sur ce match.
                if ($nextProduct > $max) {
                    $smaller = null;
                    foreach ($entry['options'] as $opt) {
                        if ($product * $opt['cote'] <= $max) {
                            $smaller = $opt;
                            break;
                        }
                    }
                    if ($smaller === null) {
                        continue;
                    }
                    $pick = $smaller;
                    $nextProduct = $product * $pick['cote'];
                }

                $selected[] = $pick;
                $usedKeys[$entry['match_key']] = true;
                $product = $nextProduct;

                if (count($selected) >= $minLegs && $product >= $min && $product <= $max) {
                    break;
                }
            }

            // Si le produit reste sous $min malgré maxLegs atteint ou fin de liste, on ajuste prudemment
            // une sélection vers une autre option SÛRE (≥ 72 %, ≤ 1,42) du même match pour rentrer dans [$min, $max].
            $attempts = 0;
            while ($product < $min && $attempts < 25 && count($selected) >= $minLegs) {
                $attempts++;
                $improved = false;

                for ($idx = count($selected) - 1; $idx >= 0; $idx--) {
                    $cur = $selected[$idx];
                    $mKey = $this->normalizeMatch($cur['match']);
                    foreach ($filteredByMatch[$mKey] ?? [] as $alt) {
                        if ($alt['cote'] <= $cur['cote']) {
                            continue;
                        }
                        $newProduct = ($product / $cur['cote']) * $alt['cote'];
                        if ($newProduct <= $max && $newProduct > $product) {
                            $selected[$idx] = $alt;
                            $product = $newProduct;
                            $improved = true;
                            break 2;
                        }
                    }
                }

                if (! $improved) {
                    break;
                }
            }

            if (count($selected) >= $minLegs && count($selected) <= $maxLegs && $product >= $min && $product <= $max) {
                $globalProb = array_reduce($selected, fn ($carry, $s) => $carry * $s['prob'], 1.0);
                $avgSafety = array_sum(array_column($selected, 'safety_score')) / count($selected);
                $leagues = count(array_unique(array_column($selected, 'championnat')));
                // Maximise la probabilité globale réelle + la sécurité moyenne + la diversification.
                $score = ($globalProb * 100) + ($avgSafety * 12) + ($leagues * 0.25) - abs($product - $target) * 0.03;

                if ($score > $bestComboScore) {
                    $bestComboScore = $score;
                    $bestCombo = $selected;
                }
            }
        }

        return $bestCombo;
    }

    /**
     * @param array<string, mixed> $selection
     * @param array<string, mixed> $fixture
     * @param array{home: float, away: float}|null $expected
     */
    private function estimateSelectionProbability(array $selection, array $fixture, ?array $expected): ?float
    {
        $odd = (float) ($selection['cote'] ?? 0);

        if ($odd <= 1.0) {
            return null;
        }

        // Probabilité implicite sans marge approximative (marge ~5 % standard).
        $implied = min(0.92, (1 / $odd) * 0.95);

        if ($expected === null) {
            return round($implied, 4);
        }

        $key = (string) ($selection['key'] ?? '');
        $line = $this->selectionLine($selection);
        $modelProb = $this->poissonSelectionProbability($key, $line, $expected['home'], $expected['away']);

        if ($modelProb === null) {
            return round($implied, 4);
        }

        return round(($implied + $modelProb) / 2, 4);
    }

    private function poissonSelectionProbability(string $key, ?float $line, float $lambdaHome, float $lambdaAway): ?float
    {
        $homeWin = 0.0;
        $draw = 0.0;
        $awayWin = 0.0;
        $btts = 0.0;
        $over = 0.0;

        for ($h = 0; $h <= 8; $h++) {
            $ph = exp(-$lambdaHome) * pow($lambdaHome, $h) / $this->factorial($h);
            for ($a = 0; $a <= 8; $a++) {
                $p = $ph * exp(-$lambdaAway) * pow($lambdaAway, $a) / $this->factorial($a);
                if ($h > $a) {
                    $homeWin += $p;
                } elseif ($h === $a) {
                    $draw += $p;
                } else {
                    $awayWin += $p;
                }
                if ($h > 0 && $a > 0) {
                    $btts += $p;
                }
                if ($line !== null && ($h + $a) > $line) {
                    $over += $p;
                }
            }
        }

        return match ($key) {
            'home' => $homeWin,
            'away' => $awayWin,
            'draw' => $draw,
            'home_draw' => $homeWin + $draw,
            'draw_away' => $draw + $awayWin,
            'home_away' => $homeWin + $awayWin,
            'btts_yes' => $btts,
            'btts_no' => 1 - $btts,
            'over' => $line !== null ? $over : null,
            'under' => $line !== null ? 1 - $over : null,
            default => null,
        };
    }

    private function factorial(int $n): float
    {
        $result = 1.0;
        for ($i = 2; $i <= $n; $i++) {
            $result *= $i;
        }

        return $result;
    }

    /**
     * @param array<int, array<string, mixed>> $fixtures
     * @return array<string, array<string, mixed>>
     */
    private function indexFixtures(array $fixtures): array
    {
        $index = [];
        foreach ($fixtures as $fixture) {
            $key = $this->normalizeMatch((string) ($fixture['match'] ?? ''));
            if ($key !== '') {
                $index[$key] = $fixture;
            }
        }

        return $index;
    }

    /**
     * @param array<string, mixed>|null $fixture
     * @return array<string, mixed>
     */
    private function matchFixtureSelection(?array $fixture, string $pronostic, float $odd): array
    {
        if (! $fixture) {
            return [];
        }

        $base = [
            'fixture_id' => $fixture['id'] ?? null,
            'league_id' => $fixture['league_id'] ?? null,
            'event_id' => $fixture['event_id'] ?? null,
            'sport' => $fixture['sport'] ?? 'football',
            'competition' => $fixture['competition'] ?? '',
            'match' => $fixture['match'] ?? '',
            'home' => $fixture['home'] ?? '',
            'away' => $fixture['away'] ?? '',
            'kickoff' => $fixture['kickoff'] ?? null,
            'kickoff_at' => $fixture['kickoff_at'] ?? null,
        ];

        $needle = mb_strtolower(trim($pronostic));
        foreach ($fixture['selections'] ?? [] as $selection) {
            $explicitLabel = $this->selectionLabel($selection, $fixture);
            $label = mb_strtolower(trim($explicitLabel));
            if (($label !== '' && $label === $needle) || abs((float) ($selection['cote'] ?? 0) - $odd) < 0.03) {
                return [
                    ...$base,
                    'selection_key' => $selection['key'] ?? null,
                    'line' => $this->selectionLine($selection),
                    'marche' => $this->marketLabel((string) ($selection['key'] ?? '')),
                    'pronostic' => $explicitLabel !== '' ? $explicitLabel : $pronostic,
                ];
            }
        }

        return $base;
    }

    /**
     * Retourne la ligne numérique d'une sélection ('point' depuis OddsService ou 'line').
     *
     * @param array<string, mixed> $selection
     */
    public function selectionLine(array $selection): ?float
    {
        $raw = $selection['point'] ?? $selection['line'] ?? null;

        return is_numeric($raw) ? (float) $raw : null;
    }

    /**
     * Garantit un libellé explicite précisant le type de pari et l'équipe concernée
     * (OddsService stocke le texte sous 'label' et non 'pronostic').
     *
     * @param array<string, mixed> $selection
     * @param array<string, mixed> $fixture
     */
    public function selectionLabel(array $selection, array $fixture = []): string
    {
        $raw = trim((string) ($selection['label'] ?? $selection['pronostic'] ?? ''));
        if ($raw !== '') {
            return $raw;
        }

        $key = (string) ($selection['key'] ?? $selection['selection_key'] ?? '');
        $home = trim((string) ($fixture['home'] ?? ''));
        $away = trim((string) ($fixture['away'] ?? ''));
        $line = $this->selectionLine($selection);
        $lineStr = $line !== null ? str_replace('.', ',', rtrim(rtrim(sprintf('%.2f', $line), '0'), '.')) : '';

        return match ($key) {
            'home' => $home !== '' ? "Victoire {$home}" : 'Victoire équipe domicile',
            'away' => $away !== '' ? "Victoire {$away}" : 'Victoire équipe extérieure',
            'draw' => 'Match nul',
            'home_draw' => $home !== '' ? "Double chance 1X ({$home} ou nul)" : 'Double chance 1X',
            'draw_away' => $away !== '' ? "Double chance X2 (nul ou {$away})" : 'Double chance X2',
            'home_away' => ($home !== '' && $away !== '') ? "Double chance 12 ({$home} ou {$away})" : 'Double chance 12 (pas de match nul)',
            'over' => $lineStr !== '' ? "Plus de {$lineStr} buts" : 'Plus de buts',
            'under' => $lineStr !== '' ? "Moins de {$lineStr} buts" : 'Moins de buts',
            'btts_yes' => 'Les deux équipes marquent : Oui',
            'btts_no' => 'Les deux équipes marquent : Non',
            'spread_home' => $home !== ''
                ? "Handicap {$home} " . ($line !== null && $line > 0 ? '+' : '') . $lineStr
                : 'Handicap domicile',
            'spread_away' => $away !== ''
                ? "Handicap {$away} " . ($line !== null && $line > 0 ? '+' : '') . $lineStr
                : 'Handicap extérieur',
            default => $this->marketLabel($key),
        };
    }

    private function marketLabel(string $key): string
    {
        return match ($key) {
            'home', 'away', 'draw' => 'Résultat 1N2',
            'home_draw', 'draw_away', 'home_away' => 'Double chance',
            'over', 'under' => 'Plus / Moins de buts',
            'btts_yes', 'btts_no' => 'Les deux équipes marquent',
            'spread_home', 'spread_away' => 'Handicap',
            default => 'Marché principal',
        };
    }

    private function normalizeTier(string $raw): ?string
    {
        $clean = str_replace(['é', 'è', 'ê', ' ', '-'], ['e', 'e', 'e', '_', '_'], mb_strtolower(trim($raw)));

        return match (true) {
            str_contains($clean, 'equilibr') => 'equilibre',
            str_contains($clean, 'ambiti') => 'ambitieux',
            str_contains($clean, 'risqu') || str_contains($clean, 'gros') => 'tres_risque',
            default => null,
        };
    }

    private function normalizeConfidence(string $raw): string
    {
        $clean = str_replace(['é', 'è', 'ê'], 'e', mb_strtolower(trim($raw)));

        return match (true) {
            str_contains($clean, 'elev') => 'elevee',
            str_contains($clean, 'faib') => 'faible',
            default => 'moyenne',
        };
    }

    private function normalizeMatch(string $match): string
    {
        return preg_replace('/\s+/', ' ', mb_strtolower(trim($match))) ?: '';
    }

    private function parsePercent(mixed $value): ?int
    {
        if (is_int($value) || is_float($value)) {
            $num = (float) $value;
            return (int) round($num <= 1.0 && $num > 0 ? $num * 100 : $num);
        }

        if (is_string($value) && preg_match('/(\d+(?:[.,]\d+)?)/', $value, $match)) {
            $num = (float) str_replace(',', '.', $match[1]);
            return (int) round($num);
        }

        return null;
    }

    private function toFloat(mixed $value): float
    {
        if (is_int($value) || is_float($value)) {
            return (float) $value;
        }

        return (float) str_replace(',', '.', (string) $value);
    }

    /**
     * @return array<string, mixed>|null
     */
    private function decodeJson(string $content): ?array
    {
        $trimmed = trim($content);

        if (preg_match('/```(?:json)?\s*(\{.*\})\s*```/s', $trimmed, $match)) {
            $trimmed = $match[1];
        } elseif (($start = strpos($trimmed, '{')) !== false && ($end = strrpos($trimmed, '}')) !== false) {
            $trimmed = substr($trimmed, $start, $end - $start + 1);
        }

        $decoded = json_decode($trimmed, true);

        return is_array($decoded) ? $decoded : null;
    }

    /**
     * Extrait (selection_key, line, target_side) depuis un libellé de pronostic cartons jaunes
     * (ex. « Plus de 3,5 cartons jaunes » ou « Plus de 2,5 cartons jaunes pour Lyon »).
     *
     * @param array<string, mixed>|null $fixture
     * @return array{0: ?string, 1: ?float, 2: string}
     */
    private function parseCartonMarket(string $pronostic, ?array $fixture): array
    {
        $lower = mb_strtolower($pronostic);
        $line = null;

        if (preg_match('/(\d+[.,]5)/', $lower, $m)) {
            $line = (float) str_replace(',', '.', $m[1]);
        }

        if ($line === null) {
            return [null, null, 'total'];
        }

        $isUnder = str_contains($lower, 'moins de') || str_contains($lower, 'under');
        $side = 'total';

        if ($fixture) {
            $home = mb_strtolower(trim((string) ($fixture['home'] ?? '')));
            $away = mb_strtolower(trim((string) ($fixture['away'] ?? '')));
            if ($home !== '' && str_contains($lower, 'pour ' . $home)) {
                $side = 'home';
            } elseif ($away !== '' && str_contains($lower, 'pour ' . $away)) {
                $side = 'away';
            }
        }

        if ($isUnder) {
            return ['yellow_cards_under', $line, $side];
        }

        return [$side === 'total' ? 'yellow_cards_over' : 'team_yellow_cards_over', $line, $side];
    }
}
