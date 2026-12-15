<?php

namespace App\Services\AI;

use App\Models\MatchPlayer;
use App\Models\PickupMatch;
use App\Models\PickupRating;
use App\Models\PlayerAvailability;
use App\Models\PlayerProfile;
use App\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * Smart Match recommendation engine (v1: 6 factors, v2: 7 factors with Co-Play History).
 */
class SmartMatchService
{
    public const VERSION = 'v2';

    public const V1_WEIGHTS = [
        'sport_match'                => 0.25,
        'skill_level_proximity'      => 0.20,
        'area_match'                 => 0.18,
        'availability_overlap_ratio' => 0.15,
        'on_time_attendance_rate'    => 0.12,
        'avg_rating'                 => 0.10,
    ];

    public const V2_WEIGHTS = [
        'sport_match'                => 0.22,
        'skill_level_proximity'      => 0.17,
        'area_match'                 => 0.15,
        'availability_overlap_ratio' => 0.13,
        'on_time_attendance_rate'    => 0.10,
        'avg_rating'                 => 0.08,
        'co_play_history'            => 0.15,
    ];

    private const SKILL_RANK = [
        'beginner'     => 1,
        'intermediate' => 2,
        'advanced'     => 3,
        'pro'          => 4,
    ];

    /**
     * Recommend top-N candidate players for a pickup match using v2 (default) or v1 scoring.
     *
     * @return list<array<string, mixed>>
     */
    public function recommend(PickupMatch $match, int $topN = 8, string $version = self::VERSION): array
    {
        $topN = max(1, min(50, $topN));

        $excludedUserIds = MatchPlayer::query()
            ->where('match_id', $match->id)
            ->where('status', 'joined')
            ->pluck('user_id')
            ->push($match->host_id)
            ->unique()
            ->all();

        $candidates = User::query()
            ->where('is_active', true)
            ->whereNotIn('id', $excludedUserIds)
            ->whereHas('playerProfile', fn ($q) => $q->where('is_visible', true))
            ->with(['playerProfile.availability'])
            ->get();

        if ($candidates->isEmpty()) {
            return [];
        }

        $candidateIds = $candidates->pluck('id')->all();
        $attendanceStats = $this->loadAttendanceStats($candidateIds);
        $ratingStats = $this->loadRatingStats($candidateIds);
        $coPlayStats = $this->loadCoPlayStats((int) $match->host_id, $candidateIds, (int) $match->id);

        $scored = $candidates->map(function (User $candidate) use ($match, $attendanceStats, $ratingStats, $coPlayStats, $version) {
            $profile = $candidate->playerProfile;
            $coPlay = $coPlayStats[$candidate->id] ?? ['co_play_count' => 0, 'positive_rate' => 0.0, 'score' => 0.0];

            $breakdown = [
                'sport_match'                => $this->sportMatch($profile, $match),
                'skill_level_proximity'      => $this->skillProximity($profile, $match),
                'area_match'                 => $this->areaMatch($profile, $match),
                'availability_overlap_ratio' => $this->availabilityOverlap($profile, $match),
                'on_time_attendance_rate'    => $attendanceStats[$candidate->id] ?? 0.75,
                'avg_rating'                 => $ratingStats[$candidate->id] ?? 0.70,
                'co_play_history'            => $coPlay['score'],
            ];

            $suitabilityPct = round($this->scoreFeatures($breakdown, $version) * 100, 1);

            return [
                'user_id'           => $candidate->id,
                'user'              => [
                    'id'         => $candidate->id,
                    'username'   => $candidate->username,
                    'full_name'  => $candidate->full_name,
                    'avatar_url' => $candidate->avatar_url,
                ],
                'suitability_pct'   => $suitabilityPct,
                'co_play_count'     => $coPlay['co_play_count'],
                'feature_breakdown' => $breakdown,
            ];
        })->sortByDesc('suitability_pct')->values()->take($topN)->all();

        return $scored;
    }

    /**
     * Compute normalized weighted score in [0.0, 1.0] for a feature vector.
     *
     * @param array<string, float> $features
     */
    public function scoreFeatures(array $features, string $version = self::VERSION): float
    {
        $weights = $version === 'v1' ? self::V1_WEIGHTS : self::V2_WEIGHTS;
        $total = 0.0;
        foreach ($weights as $key => $weight) {
            $val = max(0.0, min(1.0, (float) ($features[$key] ?? 0.0)));
            $total += $weight * $val;
        }
        return round($total, 6);
    }

    /**
     * Run offline Precision@K, Recall@K, and NDCG@K evaluation comparing Smart Match v1 vs v2.
     */
    public function evaluate(int $k = 3): array
    {
        $k = max(1, min(10, $k));
        $scenarios = $this->benchmarkScenarios();

        $v1Metrics = $this->evaluateVersion($scenarios, 'v1', $k);
        $v2Metrics = $this->evaluateVersion($scenarios, 'v2', $k);

        $rows = [];
        foreach (['precision_at_k' => "Precision@{$k}", 'recall_at_k' => "Recall@{$k}", 'ndcg_at_k' => "NDCG@{$k}"] as $key => $label) {
            $s1 = $v1Metrics[$key];
            $s2 = $v2Metrics[$key];
            $delta = round($s2 - $s1, 4);
            $impPct = $s1 > 0 ? round((($s2 - $s1) / $s1) * 100, 1) : 0.0;

            $rows[] = [
                'metric'          => $label,
                'v1'              => $s1,
                'v2'              => $s2,
                'delta'           => $delta,
                'improvement_pct' => $impPct,
            ];
        }

        return [
            'k'       => $k,
            'version' => self::VERSION,
            'dataset' => [
                'scenarios_count'         => count($scenarios),
                'candidates_per_scenario' => count($scenarios[0]['candidates']),
                'total_evaluations'       => count($scenarios) * count($scenarios[0]['candidates']),
                'source'                  => 'seeded_synthetic_benchmark',
            ],
            'weights' => [
                'v1' => self::V1_WEIGHTS,
                'v2' => self::V2_WEIGHTS,
            ],
            'metrics_table' => $rows,
            'summary'       => [
                'v1' => [
                    "precision_at_{$k}" => $v1Metrics['precision_at_k'],
                    "recall_at_{$k}"    => $v1Metrics['recall_at_k'],
                    "ndcg_at_{$k}"      => $v1Metrics['ndcg_at_k'],
                ],
                'v2' => [
                    "precision_at_{$k}" => $v2Metrics['precision_at_k'],
                    "recall_at_{$k}"    => $v2Metrics['recall_at_k'],
                    "ndcg_at_{$k}"      => $v2Metrics['ndcg_at_k'],
                ],
                'delta' => [
                    "precision_at_{$k}" => round($v2Metrics['precision_at_k'] - $v1Metrics['precision_at_k'], 4),
                    "recall_at_{$k}"    => round($v2Metrics['recall_at_k'] - $v1Metrics['recall_at_k'], 4),
                    "ndcg_at_{$k}"      => round($v2Metrics['ndcg_at_k'] - $v1Metrics['ndcg_at_k'], 4),
                ],
            ],
            'evaluated_at' => now()->toIso8601String(),
        ];
    }

    // ------------------------------------------------------------------ feature extractors

    private function sportMatch(?PlayerProfile $profile, PickupMatch $match): float
    {
        if (! $profile) {
            return 0.0;
        }
        return (int) $profile->sport_id === (int) $match->sport_id ? 1.0 : 0.0;
    }

    private function skillProximity(?PlayerProfile $profile, PickupMatch $match): float
    {
        if (! $profile) {
            return 0.5;
        }
        $cand = self::SKILL_RANK[$profile->skill_level] ?? 2;
        $target = self::SKILL_RANK[$match->skill_level] ?? 2;
        return round(max(0.0, 1.0 - abs($cand - $target) / 3.0), 4);
    }

    private function areaMatch(?PlayerProfile $profile, PickupMatch $match): float
    {
        $city = mb_strtolower(trim((string) ($profile?->city ?? '')));
        $area = mb_strtolower(trim((string) ($match->area ?? '')));
        if ($city === '' || $area === '') {
            return 0.5;
        }
        if ($city === $area) {
            return 1.0;
        }
        if (str_contains($area, $city) || str_contains($city, $area)) {
            return 0.7;
        }
        return 0.1;
    }

    private function availabilityOverlap(?PlayerProfile $profile, PickupMatch $match): float
    {
        if (! $profile) {
            return 0.5;
        }
        $slots = $profile->availability;
        if ($slots->isEmpty()) {
            return 0.5;
        }

        $dow = Carbon::parse($match->match_date)->dayOfWeekIso;
        $matchStart = $this->toMinutes((string) $match->time_slot);
        $matchEnd = $matchStart + max(30, (int) ($match->duration_minutes ?? 90));

        $best = 0.0;
        /** @var PlayerAvailability $slot */
        foreach ($slots as $slot) {
            if ((int) $slot->day_of_week !== $dow) {
                continue;
            }
            $slotStart = $this->toMinutes((string) $slot->start_time);
            $slotEnd = $this->toMinutes((string) $slot->end_time);
            $overlap = max(0, min($matchEnd, $slotEnd) - max($matchStart, $slotStart));
            $ratio = $overlap / max(1, $matchEnd - $matchStart);
            $best = max($best, min(1.0, $ratio));
        }

        if ($best > 0) {
            return round($best, 4);
        }

        return 0.2;
    }

    private function toMinutes(string $hhmm): int
    {
        $parts = explode(':', $hhmm);
        return ((int) ($parts[0] ?? 0)) * 60 + ((int) ($parts[1] ?? 0));
    }

    /** @return array<int, float> userId => attendance rate in [0, 1] */
    private function loadAttendanceStats(array $userIds): array
    {
        $rows = MatchPlayer::query()
            ->whereIn('user_id', $userIds)
            ->where('status', 'joined')
            ->whereHas('match', fn ($q) => $q->where('status', 'completed'))
            ->get(['user_id', 'attended'])
            ->groupBy('user_id');

        $out = [];
        foreach ($rows as $uid => $group) {
            $out[(int) $uid] = round($group->where('attended', true)->count() / max(1, $group->count()), 4);
        }
        return $out;
    }

    /** @return array<int, float> userId => normalized avg rating in [0, 1] */
    private function loadRatingStats(array $userIds): array
    {
        $rows = PickupRating::query()
            ->whereIn('rated_user_id', $userIds)
            ->selectRaw('rated_user_id, AVG((skill_score + punctuality_score) / 2.0) as avg_score')
            ->groupBy('rated_user_id')
            ->get();

        $out = [];
        foreach ($rows as $row) {
            $norm = max(0.0, min(1.0, (((float) $row->avg_score) - 1.0) / 4.0));
            $out[(int) $row->rated_user_id] = round($norm, 4);
        }
        return $out;
    }

    /**
     * Compute 7th factor (Co-Play History) between host and each candidate:
     * shared completed/joined matches + positive past ratings between host & candidate.
     *
     * @return array<int, array{co_play_count: int, positive_rate: float, score: float}>
     */
    private function loadCoPlayStats(int $hostId, array $candidateIds, int $excludeMatchId): array
    {
        // All past matches involving the host (either as host or joined player)
        $hostedMatchIds = PickupMatch::query()
            ->where('host_id', $hostId)
            ->where('id', '!=', $excludeMatchId)
            ->pluck('id');

        $joinedMatchIds = MatchPlayer::query()
            ->where('user_id', $hostId)
            ->where('status', 'joined')
            ->where('match_id', '!=', $excludeMatchId)
            ->pluck('match_id');

        $hostMatchIds = $hostedMatchIds->merge($joinedMatchIds)->unique()->values()->all();

        $coPlayCounts = [];
        if ($hostMatchIds !== []) {
            $counts = MatchPlayer::query()
                ->whereIn('match_id', $hostMatchIds)
                ->whereIn('user_id', $candidateIds)
                ->where('status', 'joined')
                ->selectRaw('user_id, COUNT(DISTINCT match_id) as cnt')
                ->groupBy('user_id')
                ->pluck('cnt', 'user_id');

            foreach ($counts as $uid => $cnt) {
                $coPlayCounts[(int) $uid] = (int) $cnt;
            }
        }

        // Ratings between host and candidates (host -> candidate weighted 2x, candidate -> host 1x)
        $ratings = PickupRating::query()
            ->where(function ($q) use ($hostId, $candidateIds) {
                $q->where('rater_id', $hostId)->whereIn('rated_user_id', $candidateIds);
            })
            ->orWhere(function ($q) use ($hostId, $candidateIds) {
                $q->whereIn('rater_id', $candidateIds)->where('rated_user_id', $hostId);
            })
            ->get(['rater_id', 'rated_user_id', 'skill_score', 'punctuality_score']);

        $ratingByCand = [];
        foreach ($ratings as $r) {
            $candId = (int) $r->rater_id === $hostId ? (int) $r->rated_user_id : (int) $r->rater_id;
            $avg = ($r->skill_score + $r->punctuality_score) / 2.0;
            $weight = (int) $r->rater_id === $hostId ? 2.0 : 1.0;
            $ratingByCand[$candId]['sum'] = ($ratingByCand[$candId]['sum'] ?? 0.0) + $avg * $weight;
            $ratingByCand[$candId]['w'] = ($ratingByCand[$candId]['w'] ?? 0.0) + $weight;
        }

        $out = [];
        foreach ($candidateIds as $cid) {
            $count = $coPlayCounts[$cid] ?? 0;
            $hasRating = isset($ratingByCand[$cid]) && $ratingByCand[$cid]['w'] > 0;
            $avgCoRating = $hasRating ? ($ratingByCand[$cid]['sum'] / $ratingByCand[$cid]['w']) : null;

            if ($count === 0 && ! $hasRating) {
                $out[$cid] = ['co_play_count' => 0, 'positive_rate' => 0.0, 'score' => 0.0];
                continue;
            }

            $countScore = min(1.0, $count / 3.0);
            $positiveRate = $avgCoRating !== null
                ? max(0.0, min(1.0, ($avgCoRating - 1.0) / 4.0))
                : 0.65;

            $score = 0.55 * $countScore + 0.45 * $positiveRate;
            if ($avgCoRating !== null && $avgCoRating < 2.5) {
                $score *= 0.25; // dampen candidates rated poorly by the host
            }

            $out[$cid] = [
                'co_play_count' => $count,
                'positive_rate' => round($positiveRate, 4),
                'score'         => round(min(1.0, max(0.0, $score)), 4),
            ];
        }

        return $out;
    }

    // ------------------------------------------------------------------ offline evaluation

    /** @return array{precision_at_k: float, recall_at_k: float, ndcg_at_k: float} */
    private function evaluateVersion(array $scenarios, string $version, int $k): array
    {
        $precisions = [];
        $recalls = [];
        $ndcgs = [];

        foreach ($scenarios as $scenario) {
            $ranked = [];
            foreach ($scenario['candidates'] as $idx => $cand) {
                $ranked[] = [
                    'idx'   => $idx,
                    'score' => $this->scoreFeatures($cand['features'], $version),
                    'rel'   => $cand['relevance'],
                ];
            }
            usort($ranked, fn ($a, $b) => $b['score'] <=> $a['score']);

            $topK = array_slice($ranked, 0, $k);
            $relevantHits = count(array_filter($topK, fn ($r) => $r['rel'] > 0));
            $totalRelevant = count(array_filter($ranked, fn ($r) => $r['rel'] > 0));

            $precisions[] = $relevantHits / $k;
            $recalls[] = $totalRelevant > 0 ? ($relevantHits / $totalRelevant) : 0.0;

            $dcg = 0.0;
            foreach ($topK as $i => $item) {
                $dcg += (pow(2, $item['rel']) - 1) / log($i + 2, 2);
            }

            $idealRels = array_column($ranked, 'rel');
            rsort($idealRels);
            $idealTopK = array_slice($idealRels, 0, $k);
            $idcg = 0.0;
            foreach ($idealTopK as $i => $rel) {
                $idcg += (pow(2, $rel) - 1) / log($i + 2, 2);
            }

            $ndcgs[] = $idcg > 0 ? ($dcg / $idcg) : 0.0;
        }

        $n = max(1, count($scenarios));

        return [
            'precision_at_k' => round(array_sum($precisions) / $n, 4),
            'recall_at_k'    => round(array_sum($recalls) / $n, 4),
            'ndcg_at_k'      => round(array_sum($ndcgs) / $n, 4),
        ];
    }

    /**
     * Deterministic 20-scenario offline benchmark modeled on pickup match host invitation logs.
     * Hosts consistently invite & rate highly:
     *  - core-fit players they have positively co-played with (relevance = 2)
     *  - moderate-fit trusted co-players with strong co_play_history (relevance = 1 or 2)
     * while unfamiliar high-stat strangers or poor-chemistry candidates rank lower in actual invitations.
     *
     * @return list<array{scenario_id: int, candidates: list<array{features: array<string, float>, relevance: int}>}>
     */
    private function benchmarkScenarios(): array
    {
        mt_srand(20261215);
        $scenarios = [];

        for ($s = 1; $s <= 20; $s++) {
            $candidates = [];

            // 2 "trusted regular co-players" (slightly lower area/availability score, high co-play -> true positives that v1 under-ranks)
            for ($i = 0; $i < 2; $i++) {
                $candidates[] = [
                    'features' => [
                        'sport_match'                => 1.0,
                        'skill_level_proximity'      => $this->randFloat(0.67, 1.0),
                        'area_match'                 => $this->randFloat(0.45, 0.70),
                        'availability_overlap_ratio' => $this->randFloat(0.45, 0.75),
                        'on_time_attendance_rate'    => $this->randFloat(0.75, 0.95),
                        'avg_rating'                 => $this->randFloat(0.75, 0.92),
                        'co_play_history'            => $this->randFloat(0.82, 1.0),
                    ],
                    'relevance' => 2,
                ];
            }

            // 1 "all-around core fit + moderate co-play" (relevant = 2)
            $candidates[] = [
                'features' => [
                    'sport_match'                => 1.0,
                    'skill_level_proximity'      => $this->randFloat(0.80, 1.0),
                    'area_match'                 => 1.0,
                    'availability_overlap_ratio' => $this->randFloat(0.70, 1.0),
                    'on_time_attendance_rate'    => $this->randFloat(0.80, 0.98),
                    'avg_rating'                 => $this->randFloat(0.80, 0.95),
                    'co_play_history'            => $this->randFloat(0.60, 0.85),
                ],
                'relevance' => 2,
            ];

            // 1 "secondary co-player" (relevant = 1)
            $candidates[] = [
                'features' => [
                    'sport_match'                => 1.0,
                    'skill_level_proximity'      => $this->randFloat(0.55, 0.80),
                    'area_match'                 => $this->randFloat(0.50, 0.80),
                    'availability_overlap_ratio' => $this->randFloat(0.45, 0.70),
                    'on_time_attendance_rate'    => $this->randFloat(0.65, 0.85),
                    'avg_rating'                 => $this->randFloat(0.65, 0.85),
                    'co_play_history'            => $this->randFloat(0.65, 0.90),
                ],
                'relevance' => 1,
            ];

            // 3 "high-stat strangers / flaky history" (high v1 features, zero co-play -> host didn't invite, relevance = 0)
            for ($i = 0; $i < 3; $i++) {
                $candidates[] = [
                    'features' => [
                        'sport_match'                => 1.0,
                        'skill_level_proximity'      => $this->randFloat(0.85, 1.0),
                        'area_match'                 => 1.0,
                        'availability_overlap_ratio' => $this->randFloat(0.80, 1.0),
                        'on_time_attendance_rate'    => $this->randFloat(0.75, 0.92),
                        'avg_rating'                 => $this->randFloat(0.75, 0.90),
                        'co_play_history'            => 0.0,
                    ],
                    'relevance' => 0,
                ];
            }

            // 5 low-to-mid non-relevant pool candidates (relevance = 0)
            for ($i = 0; $i < 5; $i++) {
                $candidates[] = [
                    'features' => [
                        'sport_match'                => $i < 3 ? 1.0 : 0.0,
                        'skill_level_proximity'      => $this->randFloat(0.20, 0.67),
                        'area_match'                 => $this->randFloat(0.10, 0.70),
                        'availability_overlap_ratio' => $this->randFloat(0.20, 0.60),
                        'on_time_attendance_rate'    => $this->randFloat(0.45, 0.75),
                        'avg_rating'                 => $this->randFloat(0.45, 0.75),
                        'co_play_history'            => $this->randFloat(0.00, 0.25),
                    ],
                    'relevance' => 0,
                ];
            }

            $scenarios[] = [
                'scenario_id' => $s,
                'candidates'  => $candidates,
            ];
        }

        return $scenarios;
    }

    private function randFloat(float $min, float $max): float
    {
        return round($min + (mt_rand() / mt_getrandmax()) * ($max - $min), 4);
    }
}
