<?php
namespace App\Services\AI;

use App\Models\AthleteProfile;
use App\Models\Benchmark;
use App\Models\ScoutingReport;
use App\Models\Sport;
use App\Models\SportReferenceProfile;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;

/**
 * SportScout AI engine (advisory only).
 *
 *  1. Percentile scoring  - raw metric -> z-score vs. the sport benchmark -> normal CDF -> 0-100.
 *                           Metrics where lower is better (sprint, 5 km, agility) are inverted.
 *  2. KNN recommender     - standardised-Euclidean KNN (k = 5) against seeded reference profiles.
 *  3. Comparison          - two athletes side by side against one common benchmark sport.
 */
class SportScoutService
{
    public const K = 5;
    public const TOP_N = 3;
    public const STRENGTH_THRESHOLD = 75.0;   // percentile >= 75 -> strength
    public const WEAKNESS_THRESHOLD = 40.0;   // percentile <= 40 -> weakness
    public const MIN_PERFORMANCE_METRICS = 3;

    /** Every numeric field an athlete profile can hold. `performance` = counts toward the minimum-data rule. */
    public const METRICS = [
        'height_cm'        => ['label' => 'Height',           'unit' => 'cm',  'lower_is_better' => false, 'performance' => false],
        'weight_kg'        => ['label' => 'Weight',           'unit' => 'kg',  'lower_is_better' => false, 'performance' => false],
        'sprint_100m_sec'  => ['label' => '100 m sprint',     'unit' => 's',   'lower_is_better' => true,  'performance' => true],
        'run_5km_min'      => ['label' => '5 km run',         'unit' => 'min', 'lower_is_better' => true,  'performance' => true],
        'vertical_jump_cm' => ['label' => 'Vertical jump',    'unit' => 'cm',  'lower_is_better' => false, 'performance' => true],
        'agility_sec'      => ['label' => 'Agility shuttle',  'unit' => 's',   'lower_is_better' => true,  'performance' => true],
        'endurance_level'  => ['label' => 'Endurance',        'unit' => '/10', 'lower_is_better' => false, 'performance' => true],
    ];

    private ?KnnClassifier $knn = null;
    private ?Collection $sports = null;
    private ?Collection $benchmarks = null;

    // ------------------------------------------------------------------ public API

    /** Compute a full evaluation without persisting it. */
    public function evaluate(AthleteProfile $profile, ?int $sportId = null): array
    {
        $this->assertEnoughData($profile);

        $ranking = $this->rankSports($profile);
        $targetId = $sportId ?? $ranking[0]['sport_id'];
        $sport = $this->sports()->get($targetId)
            ?? throw new InsufficientDataException('Unknown sport.');
        $score = $this->score($profile, $targetId)
            ?? throw new InsufficientDataException("Not enough benchmark data to evaluate {$sport->name}.");

        $sportScores = [];
        foreach ($this->sports() as $s) {
            $sc = $this->score($profile, $s->id);
            if ($sc) {
                $sportScores[] = ['sport_id' => $s->id, 'name' => $s->name, 'slug' => $s->slug, 'overall_score' => $sc['overall_score']];
            }
        }
        usort($sportScores, fn ($a, $b) => $b['overall_score'] <=> $a['overall_score']);

        [$strengths, $weaknesses] = $this->classify($score['metrics']);

        return [
            'overall_score' => $score['overall_score'],
            'percentile_breakdown' => [
                'benchmark_sport' => ['id' => $sport->id, 'name' => $sport->name, 'slug' => $sport->slug],
                'metrics_evaluated' => count($score['metrics']),
                'percentiles' => array_map(fn ($m) => $m['percentile'], $score['metrics']),
                'metrics' => $score['metrics'],
                'sport_scores' => $sportScores,
            ],
            'strengths' => $strengths,
            'weaknesses' => $weaknesses,
            'recommended_sports' => $this->topRecommendations($ranking),
        ];
    }

    /** Evaluate and persist a scouting report (reports are immutable snapshots). */
    public function evaluateAndStore(AthleteProfile $profile, ?int $sportId = null): ScoutingReport
    {
        $result = $this->evaluate($profile, $sportId);

        return ScoutingReport::create([
            'athlete_profile_id' => $profile->id,
            'overall_score' => $result['overall_score'],
            'percentile_breakdown' => $result['percentile_breakdown'],
            'strengths' => $result['strengths'],
            'weaknesses' => $result['weaknesses'],
            'recommended_sports' => $result['recommended_sports'],
        ]);
    }

    /** Top-N KNN sport recommendations with confidence percentages. */
    public function recommendSports(AthleteProfile $profile, int $topN = self::TOP_N): array
    {
        $this->assertEnoughData($profile);
        return $this->topRecommendations($this->rankSports($profile), $topN);
    }

    /**
     * Side-by-side comparison. Both athletes are scored against ONE benchmark sport so the percentiles
     * are comparable: the requested sport, or else the sport with the highest joint KNN confidence.
     */
    public function compare(AthleteProfile $a, AthleteProfile $b, ?int $sportId = null): array
    {
        $this->assertEnoughData($a);
        $this->assertEnoughData($b);

        $rankA = $this->rankSports($a);
        $rankB = $this->rankSports($b);

        if ($sportId === null) {
            $byId = [];
            foreach ($rankB as $row) {
                $byId[$row['sport_id']] = $row;
            }
            $best = null;
            foreach ($rankA as $row) {
                $other = $byId[$row['sport_id']] ?? null;
                if (!$other) {
                    continue;
                }
                $joint = $row['confidence'] + $other['confidence'];
                $dist = $row['nearest_distance'] + $other['nearest_distance'];
                if ($best === null || $joint > $best[0] || ($joint === $best[0] && $dist < $best[1])) {
                    $best = [$joint, $dist, $row['sport_id']];
                }
            }
            $sportId = $best[2] ?? $rankA[0]['sport_id'];
        }

        $sport = $this->sports()->get($sportId) ?? throw new InsufficientDataException('Unknown sport.');
        $scoreA = $this->score($a, $sportId) ?? throw new InsufficientDataException("Not enough benchmark data for athlete A in {$sport->name}.");
        $scoreB = $this->score($b, $sportId) ?? throw new InsufficientDataException("Not enough benchmark data for athlete B in {$sport->name}.");

        $metrics = [];
        foreach (self::METRICS as $name => $meta) {
            $va = $a->{$name};
            $vb = $b->{$name};
            $pa = $scoreA['metrics'][$name]['percentile'] ?? null;
            $pb = $scoreB['metrics'][$name]['percentile'] ?? null;

            $winner = null;
            if ($pa !== null && $pb !== null) {
                $winner = $this->winner($pa, $pb);
            } elseif ($meta['performance'] && $va !== null && $vb !== null) {
                $winner = $this->winner($meta['lower_is_better'] ? -$va : $va, $meta['lower_is_better'] ? -$vb : $vb);
            }

            $metrics[] = [
                'metric' => $name,
                'label' => $meta['label'],
                'unit' => $meta['unit'],
                'lower_is_better' => $meta['lower_is_better'],
                'a' => ['value' => $va, 'percentile' => $pa],
                'b' => ['value' => $vb, 'percentile' => $pb],
                'winner' => $winner,
            ];
        }

        [$strA, $weakA] = $this->classify($scoreA['metrics']);
        [$strB, $weakB] = $this->classify($scoreB['metrics']);

        return [
            'benchmark_sport' => ['id' => $sport->id, 'name' => $sport->name, 'slug' => $sport->slug],
            'overall' => [
                'a' => $scoreA['overall_score'],
                'b' => $scoreB['overall_score'],
                'winner' => $this->winner($scoreA['overall_score'], $scoreB['overall_score']),
            ],
            'metrics' => $metrics,
            'athletes' => [
                'a' => ['overall_score' => $scoreA['overall_score'], 'strengths' => $strA, 'weaknesses' => $weakA, 'recommended_sports' => $this->topRecommendations($rankA)],
                'b' => ['overall_score' => $scoreB['overall_score'], 'strengths' => $strB, 'weaknesses' => $weakB, 'recommended_sports' => $this->topRecommendations($rankB)],
            ],
        ];
    }

    // ------------------------------------------------------------------ math helpers

    /** Standard normal CDF (Abramowitz & Stegun 7.1.26 erf approximation, |error| < 1.5e-7). */
    public static function normalCdf(float $z): float
    {
        $x = abs($z) / M_SQRT2;
        $t = 1.0 / (1.0 + 0.3275911 * $x);
        $poly = ((((1.061405429 * $t - 1.453152027) * $t + 1.421413741) * $t - 0.284496736) * $t + 0.254829592) * $t;
        $erf = 1.0 - $poly * exp(-$x * $x);
        return $z >= 0 ? 0.5 * (1.0 + $erf) : 0.5 * (1.0 - $erf);
    }

    /** z-score oriented so that a positive value always means "better than the benchmark mean". */
    public static function zScore(float $value, float $mean, float $std, bool $lowerIsBetter): float
    {
        $z = ($value - $mean) / max($std, 1e-9);
        return $lowerIsBetter ? -$z : $z;
    }

    public static function percentile(float $value, float $mean, float $std, bool $lowerIsBetter): float
    {
        return self::normalCdf(self::zScore($value, $mean, $std, $lowerIsBetter)) * 100.0;
    }

    // ------------------------------------------------------------------ internals

    /** @return array{overall_score:float, metrics:array<string,array>}|null */
    private function score(AthleteProfile $profile, int $sportId): ?array
    {
        $benchmarks = $this->benchmarks()->get($sportId);
        if (!$benchmarks) {
            return null;
        }

        $metrics = [];
        $weighted = 0.0;
        $weights = 0.0;
        foreach ($benchmarks as $bm) {
            $meta = self::METRICS[$bm->metric_name] ?? null;
            $value = $meta ? $profile->{$bm->metric_name} : null;
            if ($value === null) {
                continue;
            }
            $z = self::zScore((float) $value, $bm->mean_value, $bm->std_dev, $bm->lower_is_better);
            $pct = self::normalCdf($z) * 100.0;
            $weighted += $bm->weight * $pct;
            $weights += $bm->weight;
            $metrics[$bm->metric_name] = [
                'label' => $meta['label'],
                'unit' => $meta['unit'],
                'value' => (float) $value,
                'percentile' => round($pct, 1),
                'z_score' => round($z, 3),
                'mean' => $bm->mean_value,
                'std_dev' => $bm->std_dev,
                'weight' => $bm->weight,
                'lower_is_better' => $bm->lower_is_better,
            ];
        }

        if (count($metrics) < self::MIN_PERFORMANCE_METRICS || $weights <= 0) {
            return null;
        }

        return ['overall_score' => round(min(100.0, max(0.0, $weighted / $weights)), 1), 'metrics' => $metrics];
    }

    /** @return array{0:list<array>,1:list<array>} [strengths, weaknesses] */
    private function classify(array $metrics): array
    {
        $strengths = [];
        $weaknesses = [];
        foreach ($metrics as $name => $m) {
            $row = ['metric' => $name, 'label' => $m['label'], 'value' => $m['value'], 'unit' => $m['unit'], 'percentile' => $m['percentile']];
            if ($m['percentile'] >= self::STRENGTH_THRESHOLD) {
                $strengths[] = $row;
            } elseif ($m['percentile'] <= self::WEAKNESS_THRESHOLD) {
                $weaknesses[] = $row;
            }
        }
        usort($strengths, fn ($x, $y) => $y['percentile'] <=> $x['percentile']);
        usort($weaknesses, fn ($x, $y) => $x['percentile'] <=> $y['percentile']);
        return [$strengths, $weaknesses];
    }

    /** All sports ranked by KNN confidence, enriched with sport info. */
    private function rankSports(AthleteProfile $profile): array
    {
        $rows = [];
        foreach ($this->classifier()->rank($this->vectorFrom($profile)) as $row) {
            $sport = $this->sports()->get($row['label']);
            if ($sport) {
                $rows[] = [
                    'sport_id' => $sport->id, 'name' => $sport->name, 'slug' => $sport->slug,
                    'confidence' => $row['confidence'], 'votes' => $row['votes'], 'nearest_distance' => $row['nearest_distance'],
                ];
            }
        }
        if ($rows === []) {
            throw new InsufficientDataException('No sport reference data available.');
        }
        return $rows;
    }

    private function topRecommendations(array $ranking, int $topN = self::TOP_N): array
    {
        return array_map(
            fn ($r) => ['sport_id' => $r['sport_id'], 'name' => $r['name'], 'slug' => $r['slug'], 'confidence' => $r['confidence'], 'neighbors' => $r['votes']],
            array_slice($ranking, 0, $topN),
        );
    }

    private function assertEnoughData(AthleteProfile $profile): void
    {
        $present = 0;
        foreach (self::METRICS as $name => $meta) {
            if ($meta['performance'] && $profile->{$name} !== null) {
                $present++;
            }
        }
        if ($present < self::MIN_PERFORMANCE_METRICS) {
            throw new InsufficientDataException(
                'Not enough performance data: provide at least ' . self::MIN_PERFORMANCE_METRICS
                . ' of sprint, 5 km run, vertical jump, agility and endurance.'
            );
        }
    }

    private function vectorFrom(Model $model): array
    {
        $vector = [];
        foreach (array_keys(self::METRICS) as $name) {
            $vector[$name] = $model->{$name} !== null ? (float) $model->{$name} : null;
        }
        return $vector;
    }

    private function classifier(): KnnClassifier
    {
        if ($this->knn) {
            return $this->knn;
        }
        $samples = SportReferenceProfile::all()
            ->map(fn ($r) => ['label' => (int) $r->sport_id, 'vector' => $this->vectorFrom($r)])
            ->all();
        if (count($samples) < self::K) {
            throw new InsufficientDataException('Sport reference profiles are not seeded. Run: php artisan db:seed');
        }
        return $this->knn = (new KnnClassifier(array_keys(self::METRICS), self::K))->fit($samples);
    }

    private function sports(): Collection
    {
        return $this->sports ??= Sport::where('is_active', true)->get()->keyBy('id');
    }

    private function benchmarks(): Collection
    {
        return $this->benchmarks ??= Benchmark::all()->groupBy('sport_id');
    }

    private function winner(float $a, float $b): string
    {
        return abs($a - $b) < 0.05 ? 'tie' : ($a > $b ? 'a' : 'b');
    }
}
