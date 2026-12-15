<?php

namespace App\Services;

use App\Models\Club;
use App\Models\ClubPlayer;
use App\Support\Formations;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Http;
use Random\Engine\Mt19937;
use Random\Randomizer;

/**
 * Assistant Coach AI & Poisson Match Simulator for Football Manager Lite.
 *
 * - Line & squad analysis (ATK / MID / DEF / GK averages, <65 & out-of-position detection, bench gaps)
 * - Rule-based counter-formation recommender (with optional Gemini / OpenAI prose enhancement)
 * - Data-driven tactical Q&A handler (bilingual EN/VI, LLM-enhanced when configured)
 * - Poisson Monte Carlo match simulator (1,000 runs for win/draw/loss probabilities + simulated score & events)
 */
class FootballManagerAIService
{
    public const WEAK_RATING_THRESHOLD = 65;

    public const MONTE_CARLO_RUNS = 1000;

    private const LINE_ORDER = ['attack', 'midfield', 'defense', 'goalkeeper'];

    private const LINE_META = [
        'attack' => ['code' => 'ATK', 'label' => 'Attack'],
        'midfield' => ['code' => 'MID', 'label' => 'Midfield'],
        'defense' => ['code' => 'DEF', 'label' => 'Defense'],
        'goalkeeper' => ['code' => 'GK',  'label' => 'Goalkeeper'],
    ];

    /** Rule-based counter-formation matrix against the 4 core tactical setups. */
    private const COUNTER_MATRIX = [
        '4-3-3' => [
            'recommended' => '4-2-3-1',
            'alternative' => '3-5-2',
            'key_tactics' => [
                'Deploy a double pivot (2 CDM) to screen half-spaces and cut supply to inverted wingers (LW/RW).',
                'Position a #10 (CAM) in the pocket behind the opponent\'s lone holding midfielder.',
                'Keep full-backs disciplined in 4v3 defensive transitions against their front three.',
            ],
            'explanation' => 'Against 4-3-3, a 4-2-3-1 neutralizes their midfield triangle with a double pivot while placing a dedicated #10 between their midfield and back four. Your wingers pin their advancing full-backs, forcing their 4-3-3 into sterile side-to-side circulation.',
        ],
        '4-4-2' => [
            'recommended' => '4-3-3',
            'alternative' => '4-2-3-1',
            'key_tactics' => [
                'Overload central midfield 3v2 against their flat two-man midfield.',
                'Use a deep-lying CDM to pass around their two-striker press and trigger quick transitions.',
                'Stretch their compact banks of four by keeping LW and RW high on the touchline.',
            ],
            'explanation' => 'A 4-3-3 naturally outnumbers 4-4-2 in central midfield (3v2). With an anchor CDM dropping between the center-backs and two #8s operating in the half-spaces, you dominate possession and isolate their full-backs against wide forwards.',
        ],
        '3-5-2' => [
            'recommended' => '4-3-3',
            'alternative' => '4-2-3-1',
            'key_tactics' => [
                'Station high-and-wide wingers (LW/RW) to exploit the space vacated behind advancing wing-backs.',
                'Attack the outer center-backs in 1v1 wide channels before their midfield five can shuffle across.',
                'Use a 4-man backline plus CDM screen to track both central strikers without losing width.',
            ],
            'explanation' => 'Against 3-5-2, a 4-3-3 attacks the structural Achilles\' heel behind the opponent\'s wing-backs. Keeping two wingers high pins their wing-backs deep, turning their 3-5-2 into a passive 5-3-2 while your midfield three competes evenly inside.',
        ],
        '4-2-3-1' => [
            'recommended' => '3-5-2',
            'alternative' => '4-3-3',
            'key_tactics' => [
                'Use two strikers (2 ST) to occupy both center-backs and prevent their full-backs from overlapping.',
                'Match their three-man midfield core (2 CDM + CAM) with a 3-player central engine room.',
                'Back three provides spare defensive cover against their lone striker and late CAM runs.',
            ],
            'explanation' => 'A 3-5-2 counters 4-2-3-1 by pinning both center-backs with twin strikers while matching their double pivot and #10 in the middle third. Three center-backs ensure you always maintain a spare defender against their lone forward and attacking midfielder.',
        ],
    ];

    /**
     * Full squad & tactical line analysis for a club.
     *
     * @param  array<string|int, int|null>|null  $customSlots
     */
    public function analyze(
        Club $club,
        ?string $opponentFormation = null,
        ?string $customFormation = null,
        ?array $customSlots = null,
    ): array {
        $club->loadMissing(['players', 'lineups']);

        $resolved = $this->resolveLineup($club, $customFormation, $customSlots);
        $formation = $resolved['formation'];
        $slotAssignments = $resolved['slots']; // index 0..10 => ['role' => ..., 'player' => ClubPlayer|null]

        $lineBuckets = [
            'attack' => ['raw' => [], 'effective' => [], 'expected' => 0],
            'midfield' => ['raw' => [], 'effective' => [], 'expected' => 0],
            'defense' => ['raw' => [], 'effective' => [], 'expected' => 0],
            'goalkeeper' => ['raw' => [], 'effective' => [], 'expected' => 0],
        ];

        $weakPositions = [];
        $starterIds = [];
        $effectiveSum = 0.0;
        $filledCount = 0;

        foreach ($slotAssignments as $idx => $entry) {
            $role = $entry['role'];
            /** @var ClubPlayer|null $player */
            $player = $entry['player'];
            $line = Formations::lineFor($role);
            $lineBuckets[$line]['expected']++;

            if (! $player) {
                $weakPositions[] = [
                    'slot_index' => $idx,
                    'slot_role' => $role,
                    'line' => $line,
                    'severity' => 'critical',
                    'reasons' => ["Empty {$role} slot — no starter assigned."],
                    'player' => null,
                ];

                continue;
            }

            $starterIds[$player->id] = true;
            $filledCount++;

            $outOfPosition = $player->position !== $role;
            $penalty = $this->positionPenalty($player->position, $role);
            $effectiveRating = max(1, $player->overall_rating - $penalty);
            $effectiveSum += $effectiveRating;

            $lineBuckets[$line]['raw'][] = $player->overall_rating;
            $lineBuckets[$line]['effective'][] = $effectiveRating;

            $reasons = [];
            if ($player->overall_rating < self::WEAK_RATING_THRESHOLD) {
                $reasons[] = sprintf('Low rating (%d OVR < %d threshold)', $player->overall_rating, self::WEAK_RATING_THRESHOLD);
            } elseif ($effectiveRating < self::WEAK_RATING_THRESHOLD) {
                $reasons[] = sprintf('Effective rating drops to %d (< %d) out of position', $effectiveRating, self::WEAK_RATING_THRESHOLD);
            }
            if ($outOfPosition) {
                $reasons[] = sprintf('Out of position (%s playing %s, -%d OVR)', $player->position, $role, $penalty);
            }

            if ($reasons !== []) {
                $weakPositions[] = [
                    'slot_index' => $idx,
                    'slot_role' => $role,
                    'line' => $line,
                    'severity' => ($player->overall_rating < self::WEAK_RATING_THRESHOLD || $penalty >= 12) ? 'critical' : 'warning',
                    'reasons' => $reasons,
                    'player' => [
                        'id' => $player->id,
                        'name' => $player->name,
                        'jersey_number' => $player->jersey_number,
                        'position' => $player->position,
                        'overall_rating' => $player->overall_rating,
                        'effective_rating' => $effectiveRating,
                    ],
                ];
            }
        }

        $lineRatings = [];
        foreach (self::LINE_ORDER as $lineKey) {
            $bucket = $lineBuckets[$lineKey];
            $meta = self::LINE_META[$lineKey];
            $count = count($bucket['effective']);
            $avg = $count > 0 ? round(array_sum($bucket['effective']) / $count, 1) : 0.0;
            $rawAvg = $count > 0 ? round(array_sum($bucket['raw']) / $count, 1) : 0.0;

            $lineRatings[$lineKey] = [
                'code' => $meta['code'],
                'label' => $meta['label'],
                'average' => $avg,
                'raw_average' => $rawAvg,
                'players_count' => $count,
                'expected_slots' => $bucket['expected'],
            ];
        }

        $benchGaps = $this->analyzeBenchGaps($club->players, $starterIds, $formation);
        $overallRating = $filledCount > 0 ? round($effectiveSum / $filledCount, 1) : 0.0;

        $analysis = [
            'club_id' => $club->id,
            'club_name' => $club->name,
            'formation' => $formation,
            'tactical_style' => $club->tactical_style,
            'lineup_source' => $resolved['source'],
            'overall_rating' => $overallRating,
            'starters_count' => $filledCount,
            'line_ratings' => $lineRatings,
            'weak_positions' => $weakPositions,
            'bench_gaps' => $benchGaps,
        ];

        $oppFormation = $opponentFormation && isset(self::COUNTER_MATRIX[$opponentFormation])
            ? $opponentFormation
            : '4-3-3';
        $analysis['counter_formation'] = $this->recommendCounterFormation($oppFormation, $club, $analysis);
        $analysis['summary'] = $this->buildExecutiveSummary($analysis);

        return $analysis;
    }

    /**
     * Recommend optimal counter-formation against an opponent's formation.
     */
    public function recommendCounterFormation(string $opponentFormation, Club $club, ?array $analysis = null): array
    {
        $opp = isset(self::COUNTER_MATRIX[$opponentFormation]) ? $opponentFormation : '4-3-3';
        $rule = self::COUNTER_MATRIX[$opp];
        $recommended = $rule['recommended'];
        $alternative = $rule['alternative'];

        $club->loadMissing('players');
        $fitScore = $this->formationFitScore($club->players, $recommended);
        $altFitScore = $this->formationFitScore($club->players, $alternative);

        $explanation = $rule['explanation'];
        $source = 'tactical_matrix';

        if (! app()->environment('testing')) {
            $llmPrompt = sprintf(
                'You are an experienced football assistant coach. The user\'s club "%s" (style: %s, current formation: %s, squad size: %d, fit score for %s: %.1f/100) faces an opponent playing %s. Our tactical matrix recommends %s (alternative %s). Write 2-3 concise tactical sentences explaining why %s counters %s and how the club\'s strengths fit it.',
                $club->name,
                $club->tactical_style,
                $analysis['formation'] ?? $club->formation,
                $club->players->count(),
                $recommended,
                $fitScore,
                $opp,
                $recommended,
                $alternative,
                $recommended,
                $opp,
            );
            $llmText = $this->callConfiguredLlm($llmPrompt);
            if ($llmText !== null) {
                $explanation = $llmText;
                $source = 'llm';
            }
        }

        return [
            'opponent_formation' => $opp,
            'recommended_formation' => $recommended,
            'alternative_formation' => $alternative,
            'squad_fit_score' => $fitScore,
            'alternative_fit_score' => $altFitScore,
            'key_tactics' => $rule['key_tactics'],
            'explanation' => $explanation,
            'source' => $source,
        ];
    }

    /**
     * Answer a manager's tactical question directly from the club's real lineup and squad metrics.
     *
     * @param  array<string|int, int|null>|null  $customSlots
     */
    public function answerQuestion(
        Club $club,
        string $question,
        ?string $opponentFormation = null,
        ?string $customFormation = null,
        ?array $customSlots = null,
    ): array {
        $club->loadMissing(['players', 'lineups']);
        $analysis = $this->analyze($club, $opponentFormation, $customFormation, $customSlots);
        $resolved = $this->resolveLineup($club, $customFormation, $customSlots);

        $isVietnamese = $this->looksVietnamese($question);
        $language = $isVietnamese ? 'vi' : 'en';

        $llmAnswer = null;
        if (! app()->environment('testing')) {
            $llmAnswer = $this->callConfiguredLlm($this->buildQaPrompt($club, $analysis, $question, $language));
        }

        if ($llmAnswer !== null) {
            $answer = $llmAnswer;
            $source = 'llm';
            $highlights = $this->extractHighlights($analysis, $language);
        } else {
            [$answer, $highlights] = $this->buildRuleBasedAnswer($club, $analysis, $resolved['slots'], $question, $language);
            $source = 'rule_engine';
        }

        return [
            'club_id' => $club->id,
            'question' => $question,
            'answer' => $answer,
            'language' => $language,
            'source' => $source,
            'highlights' => $highlights,
            'analysis_snapshot' => [
                'formation' => $analysis['formation'],
                'overall_rating' => $analysis['overall_rating'],
                'line_ratings' => $analysis['line_ratings'],
                'weak_count' => count($analysis['weak_positions']),
                'missing_bench_count' => count($analysis['bench_gaps']['required_missing_positions']),
            ],
        ];
    }

    /**
     * Poisson Match Simulator over 1,000 Monte Carlo runs + single match simulation with key events.
     */
    public function simulateMatch(
        Club $homeClub,
        Club $awayClub,
        int $iterations = self::MONTE_CARLO_RUNS,
        ?int $seed = null,
    ): array {
        $iterations = max(100, min(5000, $iterations));

        $homeClub->loadMissing(['players', 'lineups']);
        $awayClub->loadMissing(['players', 'lineups']);

        $homeAnalysis = $this->analyze($homeClub);
        $awayAnalysis = $this->analyze($awayClub);

        $homeLines = $this->effectiveMatchLines($homeAnalysis['line_ratings'], $homeClub->tactical_style);
        $awayLines = $this->effectiveMatchLines($awayAnalysis['line_ratings'], $awayClub->tactical_style);

        // Expected goals (lambda_A, lambda_B) from Attack vs Opponent Defense + Midfield control factor
        $lambdaHome = $this->computeLambda($homeLines, $awayLines, isHome: true);
        $lambdaAway = $this->computeLambda($awayLines, $homeLines, isHome: false);

        $rng = $seed !== null ? new Randomizer(new Mt19937($seed)) : new Randomizer;

        $homeWins = 0;
        $draws = 0;
        $awayWins = 0;
        $sumHomeGoals = 0;
        $sumAwayGoals = 0;
        $scoreFreq = [];

        for ($i = 0; $i < $iterations; $i++) {
            $hg = $this->samplePoisson($lambdaHome, $rng);
            $ag = $this->samplePoisson($lambdaAway, $rng);

            $sumHomeGoals += $hg;
            $sumAwayGoals += $ag;

            if ($hg > $ag) {
                $homeWins++;
            } elseif ($hg < $ag) {
                $awayWins++;
            } else {
                $draws++;
            }

            $key = "{$hg}-{$ag}";
            $scoreFreq[$key] = ($scoreFreq[$key] ?? 0) + 1;
        }

        arsort($scoreFreq);
        $topKey = (string) array_key_first($scoreFreq);
        [$topH, $topA] = array_map('intval', explode('-', $topKey));

        $homeWinPct = round(($homeWins / $iterations) * 100, 1);
        $drawPct = round(($draws / $iterations) * 100, 1);
        $awayWinPct = round(max(0.0, 100.0 - $homeWinPct - $drawPct), 1);

        // Sample the featured simulated match scoreline from the Poisson distributions
        $simHomeGoals = $this->samplePoisson($lambdaHome, $rng);
        $simAwayGoals = $this->samplePoisson($lambdaAway, $rng);

        $homeMid = $homeLines['midfield'];
        $awayMid = $awayLines['midfield'];
        $homePoss = (int) round(max(30, min(70, 50 + ($homeMid - $awayMid) * 0.65)));
        $awayPoss = 100 - $homePoss;

        $homeShots = max($simHomeGoals + 2, (int) round($lambdaHome * 7.2 + $rng->getInt(-2, 3)));
        $awayShots = max($simAwayGoals + 2, (int) round($lambdaAway * 7.2 + $rng->getInt(-2, 3)));
        $homeSot = max($simHomeGoals, min($homeShots, (int) round($homeShots * 0.42) + $rng->getInt(0, 2)));
        $awaySot = max($simAwayGoals, min($awayShots, (int) round($awayShots * 0.42) + $rng->getInt(0, 2)));

        $homeLineup = $this->resolveLineup($homeClub)['slots'];
        $awayLineup = $this->resolveLineup($awayClub)['slots'];
        $events = $this->generateMatchEvents(
            $homeClub,
            $awayClub,
            $homeLineup,
            $awayLineup,
            $simHomeGoals,
            $simAwayGoals,
            $rng,
        );

        return [
            'home_club' => [
                'id' => $homeClub->id,
                'name' => $homeClub->name,
                'short_name' => $homeClub->short_name,
                'formation' => $homeAnalysis['formation'],
                'tactical_style' => $homeClub->tactical_style,
                'overall_rating' => $homeAnalysis['overall_rating'],
                'line_ratings' => $homeAnalysis['line_ratings'],
            ],
            'away_club' => [
                'id' => $awayClub->id,
                'name' => $awayClub->name,
                'short_name' => $awayClub->short_name,
                'formation' => $awayAnalysis['formation'],
                'tactical_style' => $awayClub->tactical_style,
                'overall_rating' => $awayAnalysis['overall_rating'],
                'line_ratings' => $awayAnalysis['line_ratings'],
            ],
            'expected_goals' => [
                'home' => round($lambdaHome, 2),
                'away' => round($lambdaAway, 2),
            ],
            'probabilities' => [
                'iterations' => $iterations,
                'home_win' => $homeWinPct,
                'draw' => $drawPct,
                'away_win' => $awayWinPct,
                'home_wins_count' => $homeWins,
                'draws_count' => $draws,
                'away_wins_count' => $awayWins,
                'most_likely_score' => [
                    'home' => $topH,
                    'away' => $topA,
                    'probability' => round(($scoreFreq[$topKey] / $iterations) * 100, 1),
                ],
                'avg_goals' => [
                    'home' => round($sumHomeGoals / $iterations, 2),
                    'away' => round($sumAwayGoals / $iterations, 2),
                ],
            ],
            'simulated_match' => [
                'home_goals' => $simHomeGoals,
                'away_goals' => $simAwayGoals,
                'winner' => $simHomeGoals > $simAwayGoals ? 'home' : ($simHomeGoals < $simAwayGoals ? 'away' : 'draw'),
                'stats' => [
                    'possession' => ['home' => $homePoss, 'away' => $awayPoss],
                    'shots' => ['home' => $homeShots, 'away' => $awayShots],
                    'shots_on_target' => ['home' => $homeSot, 'away' => $awaySot],
                    'expected_goals' => ['home' => round($lambdaHome, 2), 'away' => round($lambdaAway, 2)],
                ],
                'events' => $events,
            ],
        ];
    }

    /**
     * Exact Knuth Poisson sampler: samples k ~ Poisson(lambda).
     */
    public function samplePoisson(float $lambda, ?Randomizer $rng = null): int
    {
        $lambda = max(0.01, $lambda);
        $rng ??= new Randomizer;
        $limit = exp(-$lambda);
        $k = 0;
        $p = 1.0;

        do {
            $k++;
            $u = $rng->getInt(1, 1_000_000) / 1_000_000.0;
            $p *= $u;
        } while ($p > $limit && $k < 25);

        return $k - 1;
    }

    // =========================================================================
    // Internal helpers — lineup resolution, penalties, bench depth
    // =========================================================================

    /**
     * @param  array<string|int, int|null>|null  $customSlots
     * @return array{formation: string, source: string, slots: array<int, array{role: string, player: ClubPlayer|null}>}
     */
    private function resolveLineup(Club $club, ?string $customFormation = null, ?array $customSlots = null): array
    {
        $playersById = $club->players->keyBy('id');
        $active = $club->lineups->firstWhere('is_active', true) ?? $club->lineups->first();

        $formation = $customFormation ?? $active?->formation ?? $club->formation ?? '4-3-3';
        if (! isset(Formations::SLOTS[$formation])) {
            $formation = '4-3-3';
        }

        if ($customSlots !== null) {
            $rawSlots = $customSlots;
            $source = 'custom';
        } elseif ($active && is_array($active->slots)) {
            $rawSlots = $active->slots;
            $source = 'active';
        } else {
            $rawSlots = Formations::autoFill($club->players, $formation);
            $source = 'auto_xi';
        }

        $roles = Formations::SLOTS[$formation];
        $slots = [];
        foreach ($roles as $idx => $role) {
            $pid = $rawSlots[(string) $idx] ?? $rawSlots[$idx] ?? null;
            $player = $pid !== null ? $playersById->get((int) $pid) : null;
            $slots[$idx] = ['role' => $role, 'player' => $player];
        }

        return ['formation' => $formation, 'source' => $source, 'slots' => $slots];
    }

    private function positionPenalty(string $actualPos, string $slotRole): int
    {
        if ($actualPos === $slotRole) {
            return 0;
        }
        if ($actualPos === 'GK' || $slotRole === 'GK') {
            return 25;
        }
        if (Formations::lineFor($actualPos) === Formations::lineFor($slotRole)) {
            return 5;
        }

        return 12;
    }

    /**
     * @param  Collection<int, ClubPlayer>  $players
     * @param  array<int, bool>  $starterIds
     */
    private function analyzeBenchGaps(Collection $players, array $starterIds, string $formation): array
    {
        $bench = $players->reject(fn (ClubPlayer $p) => isset($starterIds[$p->id]));
        $requiredRoles = array_values(array_unique(Formations::SLOTS[$formation]));

        $byPosition = [];
        foreach (Formations::POSITIONS as $pos) {
            $byPosition[$pos] = $bench->where('position', $pos)->count();
        }

        $byLine = [
            'goalkeeper' => 0,
            'defense' => 0,
            'midfield' => 0,
            'attack' => 0,
        ];
        foreach ($bench as $p) {
            $byLine[Formations::lineFor($p->position)]++;
        }

        $missingPositions = [];
        $requiredMissing = [];
        $warnings = [];

        foreach (Formations::POSITIONS as $pos) {
            if ($byPosition[$pos] === 0) {
                $missingPositions[] = $pos;
                $inFormation = in_array($pos, $requiredRoles, true);
                if ($inFormation) {
                    $requiredMissing[] = $pos;
                }
                $warnings[] = [
                    'position' => $pos,
                    'line' => Formations::lineFor($pos),
                    'in_formation' => $inFormation,
                    'bench_count' => 0,
                    'message' => $inFormation
                        ? "No substitute {$pos} on the bench for your {$formation} setup."
                        : "0 bench depth at {$pos}.",
                ];
            }
        }

        // Surface formation-required missing positions first
        usort($warnings, fn ($a, $b) => ($b['in_formation'] <=> $a['in_formation']));

        return [
            'bench_total' => $bench->count(),
            'missing_positions' => $missingPositions,
            'required_missing_positions' => $requiredMissing,
            'by_position' => $byPosition,
            'by_line' => $byLine,
            'warnings' => $warnings,
        ];
    }

    /**
     * @param  Collection<int, ClubPlayer>  $players
     */
    private function formationFitScore(Collection $players, string $formation): float
    {
        if ($players->isEmpty() || ! isset(Formations::SLOTS[$formation])) {
            return 0.0;
        }

        $slots = Formations::autoFill($players, $formation);
        $byId = $players->keyBy('id');
        $total = 0.0;
        $roles = Formations::SLOTS[$formation];

        foreach ($roles as $idx => $role) {
            $pid = $slots[(string) $idx] ?? null;
            $player = $pid ? $byId->get($pid) : null;
            if (! $player) {
                continue;
            }
            $total += max(1, $player->overall_rating - $this->positionPenalty($player->position, $role));
        }

        return round($total / count($roles), 1);
    }

    private function buildExecutiveSummary(array $analysis): string
    {
        $weakCount = count($analysis['weak_positions']);
        $reqMissing = $analysis['bench_gaps']['required_missing_positions'];

        $sortedLines = $analysis['line_ratings'];
        uasort($sortedLines, fn ($a, $b) => $a['average'] <=> $b['average']);
        $weakestLine = reset($sortedLines);
        $strongestLine = end($sortedLines);

        $parts = [
            sprintf(
                '%s (%s) rates %.1f OVR overall; strongest line is %s (%.1f) and weakest is %s (%.1f).',
                $analysis['club_name'],
                $analysis['formation'],
                $analysis['overall_rating'],
                $strongestLine['label'],
                $strongestLine['average'],
                $weakestLine['label'],
                $weakestLine['average'],
            ),
        ];

        if ($weakCount > 0) {
            $parts[] = sprintf('%d starting slot(s) flagged for low rating (<65) or out-of-position play.', $weakCount);
        }
        if ($reqMissing !== []) {
            $parts[] = sprintf('Bench lacks cover for: %s.', implode(', ', $reqMissing));
        }

        return implode(' ', $parts);
    }

    // =========================================================================
    // Internal helpers — Q&A engine
    // =========================================================================

    private function looksVietnamese(string $text): bool
    {
        if (preg_match('/[àáạảãâầấậẩẫăằắặẳẵèéẹẻẽêềếệểễìíịỉĩòóọỏõôồốộổỗơờớợởỡùúụủũưừứựửữỳýỵỷỹđ]/iu', $text)) {
            return true;
        }

        return (bool) preg_match('/\b(doi hinh|cau thu|yeu|manh|du bi|khac che|chien thuat|so do|thu mon|hau ve|tien ve|tien dao|o dau|the nao|nen)\b/i', $text);
    }

    /**
     * @param  array<int, array{role: string, player: ClubPlayer|null}>  $slots
     * @return array{0: string, 1: list<string>}
     */
    private function buildRuleBasedAnswer(Club $club, array $analysis, array $slots, string $question, string $lang): array
    {
        $q = mb_strtolower($question);
        $lines = $analysis['line_ratings'];
        $weak = $analysis['weak_positions'];
        $reqMissing = $analysis['bench_gaps']['required_missing_positions'];
        $allMissing = $analysis['bench_gaps']['missing_positions'];

        $sortedAsc = $lines;
        uasort($sortedAsc, fn ($a, $b) => $a['average'] <=> $b['average']);
        $weakestLine = reset($sortedAsc);
        $strongestLine = end($sortedAsc);

        $highlights = $this->extractHighlights($analysis, $lang);

        // Intent 1: Weaknesses / gaps / bench depth
        if (preg_match('/(yếu|yeu|weak|lỗ hổng|lo hong|gap|thiếu|thieu|missing|bench|dự bị|du bi|vấn đề|van de|problem|issue|sai vị trí|sai vi tri|trái vị trí|trai vi tri|trái sở trường|trai so truong|out[- ]of[- ]position|kém|kem)/iu', $q)) {
            $weakList = array_map(function ($w) use ($lang) {
                $p = $w['player'];
                if (! $p) {
                    return $lang === 'vi'
                        ? "Vị trí {$w['slot_role']} đang trống"
                        : "{$w['slot_role']} slot is empty";
                }

                return $lang === 'vi'
                    ? "{$w['slot_role']}: {$p['name']} ({$p['overall_rating']} OVR — ".implode('; ', $w['reasons']).')'
                    : "{$w['slot_role']}: {$p['name']} ({$p['overall_rating']} OVR — ".implode('; ', $w['reasons']).')';
            }, array_slice($weak, 0, 4));

            if ($lang === 'vi') {
                $msg = sprintf(
                    'Phân tích %s (%s, OVR %.1f): Tuyến yếu nhất hiện tại là %s (TB %.1f điểm; ATK %.1f | MID %.1f | DEF %.1f | GK %.1f). ',
                    $club->name,
                    $analysis['formation'],
                    $analysis['overall_rating'],
                    $this->viLineName($weakestLine['code']),
                    $weakestLine['average'],
                    $lines['attack']['average'],
                    $lines['midfield']['average'],
                    $lines['defense']['average'],
                    $lines['goalkeeper']['average'],
                );
                $msg .= $weakList !== []
                    ? 'Các điểm yếu cần xử lý: '.implode('; ', $weakList).'. '
                    : 'Không có vị trí đá chính nào dưới 65 OVR hoặc đá trái sở trường. ';
                $msg .= $reqMissing !== []
                    ? 'Ghế dự bị đang thiếu người thay thế cho các vị trí trong sơ đồ: '.implode(', ', $reqMissing).'.'
                    : ($allMissing !== []
                        ? 'Đội hình chính có dự bị đủ, nhưng toàn đội thiếu nhân sự ở vị trí: '.implode(', ', $allMissing).'.'
                        : 'Chiều sâu ghế dự bị bao phủ tốt mọi vị trí.');
            } else {
                $msg = sprintf(
                    '%s (%s, %.1f OVR): Your weakest tactical line is %s (%.1f avg; ATK %.1f | MID %.1f | DEF %.1f | GK %.1f). ',
                    $club->name,
                    $analysis['formation'],
                    $analysis['overall_rating'],
                    $weakestLine['label'],
                    $weakestLine['average'],
                    $lines['attack']['average'],
                    $lines['midfield']['average'],
                    $lines['defense']['average'],
                    $lines['goalkeeper']['average'],
                );
                $msg .= $weakList !== []
                    ? 'Flagged starting spots: '.implode('; ', $weakList).'. '
                    : 'No starters are below 65 OVR or out of position. ';
                $msg .= $reqMissing !== []
                    ? 'Bench depth warning — 0 substitutes for formation roles: '.implode(', ', $reqMissing).'.'
                    : ($allMissing !== []
                        ? 'Formation starters have cover, though squad-wide bench has 0 options at: '.implode(', ', $allMissing).'.'
                        : 'Bench depth covers every position in the lineup.');
            }

            return [$msg, $highlights];
        }

        // Intent 2: Counter-formation / opponent / tactics
        if (preg_match('/(counter|khắc chế|khac che|formation|sơ đồ|so do|chiến thuật|chien thuat|tactic|4-3-3|4-4-2|3-5-2|4-2-3-1|đối thủ|doi thu|opponent)/iu', $q)) {
            $targetOpp = $analysis['counter_formation']['opponent_formation'];
            if (preg_match('/(4-3-3|4-4-2|3-5-2|4-2-3-1)/', $question, $m)) {
                $targetOpp = $m[1];
            }
            $counter = $this->recommendCounterFormation($targetOpp, $club, $analysis);

            if ($lang === 'vi') {
                $msg = sprintf(
                    'Để khắc chế sơ đồ %s của đối thủ, Trợ lý HLV đề xuất chuyển sang %s (độ phù hợp nhân sự %s: %.1f/100; phương án phụ: %s). Lý do: %s',
                    $counter['opponent_formation'],
                    $counter['recommended_formation'],
                    $club->name,
                    $counter['squad_fit_score'],
                    $counter['alternative_formation'],
                    $counter['explanation'],
                );
            } else {
                $msg = sprintf(
                    'To counter %s, switch to %s (squad fit: %.1f/100; alternative: %s). %s',
                    $counter['opponent_formation'],
                    $counter['recommended_formation'],
                    $counter['squad_fit_score'],
                    $counter['alternative_formation'],
                    $counter['explanation'],
                );
            }

            return [$msg, $highlights];
        }

        // Intent 3: Strengths / best players
        if (preg_match('/(mạnh|manh|strong|strength|best|tốt nhất|tot nhat|star|ngôi sao|ngoi sao|key|hay nhất|hay nhat)/iu', $q)) {
            $topPlayers = $club->players->sortByDesc('overall_rating')->take(3)->map(
                fn (ClubPlayer $p) => "{$p->name} ({$p->position}, {$p->overall_rating} OVR)"
            )->implode(', ');

            if ($lang === 'vi') {
                $msg = sprintf(
                    'Điểm mạnh của %s nằm ở tuyến %s (TB %.1f OVR). Những trụ cột xuất sắc nhất: %s. Bạn nên triển khai bóng qua tuyến %s để tối ưu hiệu suất.',
                    $club->name,
                    $this->viLineName($strongestLine['code']),
                    $strongestLine['average'],
                    $topPlayers ?: 'chưa có cầu thủ',
                    $this->viLineName($strongestLine['code']),
                );
            } else {
                $msg = sprintf(
                    '%s\'s biggest strength is %s (%.1f avg OVR). Top-rated squad leaders: %s. Channel buildup through your %s unit to maximize impact.',
                    $club->name,
                    $strongestLine['label'],
                    $strongestLine['average'],
                    $topPlayers ?: 'no players yet',
                    strtolower($strongestLine['label']),
                );
            }

            return [$msg, $highlights];
        }

        // Intent 4: Lineup fixes / substitutions
        if (preg_match('/(thay|sub|swap|sửa|sua|cải thiện|cai thien|improve|fix|xếp|xep|lineup|chính|chinh)/iu', $q)) {
            $suggestions = $this->suggestBenchSwaps($club->players, $slots, $lang);
            if ($lang === 'vi') {
                $msg = $suggestions !== []
                    ? 'Đề xuất điều chỉnh đội hình từ băng ghế dự bị: '.implode(' ', $suggestions)
                    : sprintf('Đội hình %s hiện tại đã tối ưu theo nhân sự sẵn có (OVR %.1f; yếu nhất ở %s %.1f).', $analysis['formation'], $analysis['overall_rating'], $this->viLineName($weakestLine['code']), $weakestLine['average']);
            } else {
                $msg = $suggestions !== []
                    ? 'Recommended bench-to-XI adjustments: '.implode(' ', $suggestions)
                    : sprintf('Your %s starting XI is already near optimal for the current squad (%.1f OVR; lowest line %s at %.1f).', $analysis['formation'], $analysis['overall_rating'], $weakestLine['label'], $weakestLine['average']);
            }

            return [$msg, $highlights];
        }

        // Default briefing
        if ($lang === 'vi') {
            $msg = sprintf(
                'Báo cáo Trợ lý HLV cho %s (%s): Điểm tổng %s OVR — ATK %.1f | MID %.1f | DEF %.1f | GK %.1f. Tuyến mạnh nhất: %s (%.1f); tuyến yếu nhất: %s (%.1f). Có %d vị trí cảnh báo và %d vị trí trong sơ đồ thiếu dự bị (%s).',
                $club->name,
                $analysis['formation'],
                $analysis['overall_rating'],
                $lines['attack']['average'],
                $lines['midfield']['average'],
                $lines['defense']['average'],
                $lines['goalkeeper']['average'],
                $this->viLineName($strongestLine['code']),
                $strongestLine['average'],
                $this->viLineName($weakestLine['code']),
                $weakestLine['average'],
                count($weak),
                count($reqMissing),
                $reqMissing !== [] ? implode(', ', $reqMissing) : 'đủ người',
            );
        } else {
            $msg = sprintf(
                'Assistant Coach briefing for %s (%s, %.1f OVR): ATK %.1f | MID %.1f | DEF %.1f | GK %.1f. Strongest unit: %s (%.1f); weakest unit: %s (%.1f). %d weak/out-of-position spot(s) detected and %d formation role(s) have 0 bench cover (%s).',
                $club->name,
                $analysis['formation'],
                $analysis['overall_rating'],
                $lines['attack']['average'],
                $lines['midfield']['average'],
                $lines['defense']['average'],
                $lines['goalkeeper']['average'],
                $strongestLine['label'],
                $strongestLine['average'],
                $weakestLine['label'],
                $weakestLine['average'],
                count($weak),
                count($reqMissing),
                $reqMissing !== [] ? implode(', ', $reqMissing) : 'all covered',
            );
        }

        return [$msg, $highlights];
    }

    /**
     * @param  Collection<int, ClubPlayer>  $players
     * @param  array<int, array{role: string, player: ClubPlayer|null}>  $slots
     * @return list<string>
     */
    private function suggestBenchSwaps(Collection $players, array $slots, string $lang): array
    {
        $starterIds = [];
        foreach ($slots as $entry) {
            if ($entry['player']) {
                $starterIds[$entry['player']->id] = true;
            }
        }
        $bench = $players->reject(fn (ClubPlayer $p) => isset($starterIds[$p->id]))->sortByDesc('overall_rating');

        $suggestions = [];
        foreach ($slots as $entry) {
            $role = $entry['role'];
            $cur = $entry['player'];
            $curEff = $cur ? max(1, $cur->overall_rating - $this->positionPenalty($cur->position, $role)) : 0;

            $better = $bench->first(function (ClubPlayer $cand) use ($role, $curEff) {
                $candEff = max(1, $cand->overall_rating - $this->positionPenalty($cand->position, $role));

                return $candEff > $curEff;
            });

            if ($better) {
                $betterEff = max(1, $better->overall_rating - $this->positionPenalty($better->position, $role));
                $suggestions[] = $lang === 'vi'
                    ? sprintf('Đưa %s (%s, %d hiệu dụng) vào thay %s ở vị trí %s.', $better->name, $better->position, $betterEff, $cur ? "{$cur->name} ({$curEff})" : 'ô trống', $role)
                    : sprintf('Start %s (%s, %d eff. OVR) at %s ahead of %s.', $better->name, $better->position, $betterEff, $role, $cur ? "{$cur->name} ({$curEff})" : 'empty slot');
                $bench = $bench->reject(fn (ClubPlayer $b) => $b->id === $better->id);
            }

            if (count($suggestions) >= 3) {
                break;
            }
        }

        return $suggestions;
    }

    /** @return list<string> */
    private function extractHighlights(array $analysis, string $lang): array
    {
        $lines = $analysis['line_ratings'];
        $highlights = [
            sprintf('ATK %.1f · MID %.1f · DEF %.1f · GK %.1f', $lines['attack']['average'], $lines['midfield']['average'], $lines['defense']['average'], $lines['goalkeeper']['average']),
        ];

        if ($analysis['weak_positions'] !== []) {
            $highlights[] = $lang === 'vi'
                ? count($analysis['weak_positions']).' vị trí yếu / trái sở trường'
                : count($analysis['weak_positions']).' weak / out-of-position slot(s)';
        }
        if ($analysis['bench_gaps']['required_missing_positions'] !== []) {
            $highlights[] = ($lang === 'vi' ? 'Thiếu dự bị: ' : 'No bench cover: ').implode(', ', $analysis['bench_gaps']['required_missing_positions']);
        }

        return $highlights;
    }

    private function viLineName(string $code): string
    {
        return match ($code) {
            'ATK' => 'Tấn công (ATK)',
            'MID' => 'Tiền vệ (MID)',
            'DEF' => 'Hàng thủ (DEF)',
            'GK' => 'Thủ môn (GK)',
            default => $code,
        };
    }

    // =========================================================================
    // Internal helpers — Poisson math & match event generation
    // =========================================================================

    private function effectiveMatchLines(array $lineRatings, string $tacticalStyle): array
    {
        // Floor empty lines gently at 45 so unpopulated clubs still simulate sensibly
        $atk = $lineRatings['attack']['average'] > 0 ? $lineRatings['attack']['average'] : 45.0;
        $mid = $lineRatings['midfield']['average'] > 0 ? $lineRatings['midfield']['average'] : 45.0;
        $def = $lineRatings['defense']['average'] > 0 ? $lineRatings['defense']['average'] : 45.0;
        $gk = $lineRatings['goalkeeper']['average'] > 0 ? $lineRatings['goalkeeper']['average'] : 45.0;

        switch ($tacticalStyle) {
            case 'pressing':
                $atk += 1.5;
                $mid += 1.0;
                $def -= 1.0;
                break;
            case 'possession':
                $mid += 2.0;
                break;
            case 'counter':
                $atk += 1.5;
                $mid -= 1.0;
                $def += 1.0;
                break;
            case 'defensive':
                $atk -= 1.5;
                $def += 2.5;
                break;
        }

        return [
            'attack' => max(25.0, min(99.0, $atk)),
            'midfield' => max(25.0, min(99.0, $mid)),
            'defense' => max(25.0, min(99.0, $def)),
            'goalkeeper' => max(25.0, min(99.0, $gk)),
        ];
    }

    private function computeLambda(array $attacker, array $defender, bool $isHome): float
    {
        $defComposite = 0.75 * $defender['defense'] + 0.25 * $defender['goalkeeper'];
        $atkVsDef = ($attacker['attack'] - $defComposite) / 100.0;
        $midControl = ($attacker['midfield'] - $defender['midfield']) / 100.0;

        $base = 1.35 * exp(1.65 * $atkVsDef + 0.85 * $midControl);
        $lambda = $isHome ? $base + 0.10 : $base;

        return max(0.25, min(4.50, $lambda));
    }

    /**
     * @param  array<int, array{role: string, player: ClubPlayer|null}>  $homeSlots
     * @param  array<int, array{role: string, player: ClubPlayer|null}>  $awaySlots
     * @return list<array<string, mixed>>
     */
    private function generateMatchEvents(
        Club $homeClub,
        Club $awayClub,
        array $homeSlots,
        array $awaySlots,
        int $homeGoals,
        int $awayGoals,
        Randomizer $rng,
    ): array {
        $events = [];

        $addGoals = function (int $count, string $side, Club $club, array $slots) use (&$events, $rng) {
            $starters = array_values(array_filter(array_map(fn ($s) => $s['player'], $slots)));
            for ($i = 0; $i < $count; $i++) {
                $minute = $rng->getInt(3, 90);
                $scorer = $this->pickWeightedPlayer($starters, 'shooting', $rng);
                $assister = $this->pickWeightedPlayer(
                    array_values(array_filter($starters, fn ($p) => $scorer && $p->id !== $scorer->id)),
                    'passing',
                    $rng,
                );
                $scorerName = $scorer?->name ?? "{$club->short_name} Forward";
                $assistName = $assister?->name;

                $events[] = [
                    'minute' => $minute,
                    'team' => $side,
                    'club_name' => $club->short_name,
                    'type' => 'goal',
                    'player' => $scorerName,
                    'assist' => $assistName,
                    'description' => $assistName
                        ? "GOAL! {$scorerName} finishes cleanly (assist: {$assistName})."
                        : "GOAL! {$scorerName} finds the back of the net.",
                ];
            }
        };

        $addGoals($homeGoals, 'home', $homeClub, $homeSlots);
        $addGoals($awayGoals, 'away', $awayClub, $awaySlots);

        // Add 3-4 non-goal highlights (saves, key chances, yellow cards)
        $homeStarters = array_values(array_filter(array_map(fn ($s) => $s['player'], $homeSlots)));
        $awayStarters = array_values(array_filter(array_map(fn ($s) => $s['player'], $awaySlots)));

        $homeGk = $homeSlots[0]['player']?->name ?? "{$homeClub->short_name} GK";
        $awayGk = $awaySlots[0]['player']?->name ?? "{$awayClub->short_name} GK";

        $events[] = [
            'minute' => $rng->getInt(12, 44),
            'team' => 'home',
            'club_name' => $homeClub->short_name,
            'type' => 'save',
            'player' => $homeGk,
            'assist' => null,
            'description' => "Big save! {$homeGk} tips a dangerous effort over the bar.",
        ];
        $events[] = [
            'minute' => $rng->getInt(46, 85),
            'team' => 'away',
            'club_name' => $awayClub->short_name,
            'type' => 'save',
            'player' => $awayGk,
            'assist' => null,
            'description' => "Crucial stop by {$awayGk} to deny a close-range strike.",
        ];

        $bookedSide = $rng->getInt(0, 1) === 0 ? 'home' : 'away';
        $bookedClub = $bookedSide === 'home' ? $homeClub : $awayClub;
        $bookedPool = $bookedSide === 'home' ? $homeStarters : $awayStarters;
        $bookedPlayer = $this->pickWeightedPlayer($bookedPool, 'defending', $rng);
        $events[] = [
            'minute' => $rng->getInt(25, 88),
            'team' => $bookedSide,
            'club_name' => $bookedClub->short_name,
            'type' => 'yellow_card',
            'player' => $bookedPlayer?->name ?? "{$bookedClub->short_name} Defender",
            'assist' => null,
            'description' => sprintf('Yellow card shown to %s for a tactical foul.', $bookedPlayer?->name ?? "{$bookedClub->short_name} Defender"),
        ];

        usort($events, fn ($a, $b) => $a['minute'] <=> $b['minute']);

        return $events;
    }

    /**
     * @param  list<ClubPlayer>  $players
     */
    private function pickWeightedPlayer(array $players, string $attribute, Randomizer $rng): ?ClubPlayer
    {
        if ($players === []) {
            return null;
        }

        $weights = [];
        $total = 0;
        foreach ($players as $p) {
            $posBoost = match ($attribute) {
                'shooting' => match ($p->position) {
                    'ST' => 45, 'LW', 'RW' => 30, 'CAM' => 22, 'CM' => 10, 'GK' => 1, default => 4,
                },
                'passing' => match ($p->position) {
                    'CAM', 'CM' => 35, 'LW', 'RW', 'CDM' => 24, 'LB', 'RB' => 16, 'GK' => 2, default => 8,
                },
                default => match ($p->position) {
                    'CB', 'CDM' => 32, 'LB', 'RB' => 24, 'CM' => 18, default => 8,
                },
            };
            $w = max(1, (int) ($p->{$attribute} ?? 50) + $posBoost);
            $weights[] = $w;
            $total += $w;
        }

        $pick = $rng->getInt(1, max(1, $total));
        $acc = 0;
        foreach ($players as $idx => $p) {
            $acc += $weights[$idx];
            if ($pick <= $acc) {
                return $p;
            }
        }

        return $players[0];
    }

    // =========================================================================
    // Optional LLM integration (Gemini / OpenAI) with deterministic fallback
    // =========================================================================

    private function buildQaPrompt(Club $club, array $analysis, string $question, string $language): string
    {
        $weakSummary = array_map(function ($w) {
            $p = $w['player'];

            return $p
                ? "{$w['slot_role']}: {$p['name']} ({$p['position']}, OVR {$p['overall_rating']}, eff {$p['effective_rating']}) - ".implode(', ', $w['reasons'])
                : "{$w['slot_role']}: EMPTY";
        }, $analysis['weak_positions']);

        $roster = $club->players->map(
            fn (ClubPlayer $p) => "{$p->name} ({$p->position}, OVR {$p->overall_rating})"
        )->implode('; ');

        return sprintf(
            "You are a concise, data-driven Football Assistant Coach. Answer in %s.\n"
            ."Club: %s | Formation: %s | Style: %s | Team OVR: %.1f\n"
            ."Line averages: ATK %.1f, MID %.1f, DEF %.1f, GK %.1f\n"
            ."Weak/out-of-position slots: %s\n"
            ."Positions with 0 bench subs (in formation): %s\n"
            ."All bench missing positions: %s\n"
            ."Squad: %s\n"
            ."Manager question: \"%s\"\n"
            .'Answer directly in 2-4 crisp sentences citing exact players, ratings, and tactical actions.',
            $language === 'vi' ? 'Vietnamese' : 'English',
            $club->name,
            $analysis['formation'],
            $club->tactical_style,
            $analysis['overall_rating'],
            $analysis['line_ratings']['attack']['average'],
            $analysis['line_ratings']['midfield']['average'],
            $analysis['line_ratings']['defense']['average'],
            $analysis['line_ratings']['goalkeeper']['average'],
            $weakSummary !== [] ? implode(' | ', $weakSummary) : 'None',
            implode(', ', $analysis['bench_gaps']['required_missing_positions']) ?: 'None',
            implode(', ', $analysis['bench_gaps']['missing_positions']) ?: 'None',
            $roster ?: 'Empty squad',
            $question,
        );
    }

    private function callConfiguredLlm(string $prompt): ?string
    {
        $geminiKey = config('services.gemini.key');
        if (is_string($geminiKey) && $geminiKey !== '') {
            try {
                $model = config('services.gemini.model', 'gemini-2.0-flash');
                $res = Http::timeout(8)->post(
                    "https://generativelanguage.googleapis.com/v1beta/models/{$model}:generateContent?key={$geminiKey}",
                    ['contents' => [['parts' => [['text' => $prompt]]]]],
                );
                if ($res->successful()) {
                    $text = data_get($res->json(), 'candidates.0.content.parts.0.text');
                    if (is_string($text) && trim($text) !== '') {
                        return trim($text);
                    }
                }
            } catch (\Throwable) {
                // Fall back cleanly
            }
        }

        $openaiKey = config('services.openai.key');
        if (is_string($openaiKey) && $openaiKey !== '') {
            try {
                $res = Http::timeout(8)
                    ->withToken($openaiKey)
                    ->post('https://api.openai.com/v1/chat/completions', [
                        'model' => config('services.openai.model', 'gpt-4o-mini'),
                        'messages' => [
                            ['role' => 'system', 'content' => 'You are an expert football assistant coach.'],
                            ['role' => 'user', 'content' => $prompt],
                        ],
                        'max_tokens' => 300,
                    ]);
                if ($res->successful()) {
                    $text = data_get($res->json(), 'choices.0.message.content');
                    if (is_string($text) && trim($text) !== '') {
                        return trim($text);
                    }
                }
            } catch (\Throwable) {
                // Fall back cleanly
            }
        }

        return null;
    }
}
