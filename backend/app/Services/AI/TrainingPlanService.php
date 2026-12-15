<?php

namespace App\Services\AI;

use App\Models\Goal;
use App\Models\Sport;
use App\Models\TrainingPlan;
use App\Models\TrainingPlanDetail;
use App\Models\User;
use App\Models\Workout;
use App\Services\SportIQ\GoalService;
use App\Services\SportIQ\MetricsService;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

class TrainingPlanService
{
    public const MAX_WEEKLY_INCREASE_RATIO = 1.10;

    /** Day-of-week template (1=Mon .. 7=Sun): never puts interval & long back-to-back, includes >=2 mandatory rest days. */
    private const WEEKLY_TEMPLATE = [
        1 => ['type' => 'rest',     'share' => 0.00],
        2 => ['type' => 'easy',     'share' => 0.22],
        3 => ['type' => 'interval', 'share' => 0.20],
        4 => ['type' => 'rest',     'share' => 0.00],
        5 => ['type' => 'easy',     'share' => 0.18],
        6 => ['type' => 'easy',     'share' => 0.12],
        7 => ['type' => 'long',     'share' => 0.28],
    ];

    public function __construct(
        private readonly MetricsService $metrics,
        private readonly GoalService $goals,
    ) {}

    /**
     * Parse either natural-language goal text (e.g. "5km 35 phút → 28 phút") or structured params.
     *
     * @return array{
     *   goal_description: string,
     *   current_distance_km: float,
     *   target_distance_km: float,
     *   current_time_min: float,
     *   target_time_min: float,
     *   current_pace: float,
     *   target_pace: float,
     *   total_weeks: int
     * }
     */
    public function parseGoal(?string $goalDescription, array $overrides = []): array
    {
        $raw = trim((string) ($goalDescription ?? ''));

        $distanceKm = 5.0;
        if ($raw !== '') {
            if (preg_match('/half\s*marathon|21\.1\s*k/iu', $raw)) {
                $distanceKm = 21.1;
            } elseif (preg_match('/\bmarathon\b|42\.2\s*k/iu', $raw)) {
                $distanceKm = 42.2;
            } elseif (preg_match('/(\d+(?:[.,]\d+)?)\s*(?:km|k)\b/iu', $raw, $m)) {
                $distanceKm = max(1.0, (float) str_replace(',', '.', $m[1]));
            }
        }

        $currentDistance = isset($overrides['current_distance_km']) && (float) $overrides['current_distance_km'] > 0
            ? (float) $overrides['current_distance_km']
            : $distanceKm;
        $targetDistance = isset($overrides['target_distance_km']) && (float) $overrides['target_distance_km'] > 0
            ? (float) $overrides['target_distance_km']
            : $distanceKm;

        [$parsedCurrentTime, $parsedTargetTime] = $this->extractTimesFromText($raw, $currentDistance, $targetDistance);

        $currentTime = isset($overrides['current_time_min']) && (float) $overrides['current_time_min'] > 0
            ? (float) $overrides['current_time_min']
            : $parsedCurrentTime;
        $targetTime = isset($overrides['target_time_min']) && (float) $overrides['target_time_min'] > 0
            ? (float) $overrides['target_time_min']
            : $parsedTargetTime;

        $currentPace = round($currentTime / max(0.5, $currentDistance), 2);
        $targetPace = round($targetTime / max(0.5, $targetDistance), 2);

        $paceImprovementRatio = $currentPace > 0 ? max(0.0, ($currentPace - $targetPace) / $currentPace) : 0.0;
        $distanceGrowthRatio = $currentDistance > 0 ? max(0.0, ($targetDistance - $currentDistance) / $currentDistance) : 0.0;

        $defaultWeeks = (int) min(16, max(4, ceil(4 + $paceImprovementRatio * 20 + $distanceGrowthRatio * 6)));
        $totalWeeks = isset($overrides['total_weeks']) && (int) $overrides['total_weeks'] >= 2
            ? min(24, (int) $overrides['total_weeks'])
            : $defaultWeeks;

        $description = $raw !== ''
            ? $raw
            : sprintf(
                '%skm %d min -> %skm %d min (%d weeks)',
                rtrim(rtrim(number_format($currentDistance, 1, '.', ''), '0'), '.'),
                (int) round($currentTime),
                rtrim(rtrim(number_format($targetDistance, 1, '.', ''), '0'), '.'),
                (int) round($targetTime),
                $totalWeeks,
            );

        return [
            'goal_description'    => $description,
            'current_distance_km' => round($currentDistance, 2),
            'target_distance_km'  => round($targetDistance, 2),
            'current_time_min'    => round($currentTime, 2),
            'target_time_min'     => round($targetTime, 2),
            'current_pace'        => $currentPace,
            'target_pace'         => $targetPace,
            'total_weeks'         => $totalWeeks,
        ];
    }

    /**
     * Build a progressive multi-week schedule respecting:
     *  - Weekly total distance increase <= 10% over the previous week
     *  - Alternating easy / interval / long workouts
     *  - Mandatory rest days every week
     *
     * @return array{weeks: list<array>, weekly_volumes: list<float>, max_increase_pct: float}
     */
    public function buildSchedule(array $parsed): array
    {
        $totalWeeks = $parsed['total_weeks'];
        $currentDist = $parsed['current_distance_km'];
        $targetDist = $parsed['target_distance_km'];
        $currentPace = $parsed['current_pace'];
        $targetPace = $parsed['target_pace'];

        // Baseline Week 1 weekly mileage grounded in current race distance.
        $baseVolume = round(max(10.0, max($currentDist, $targetDist) * 2.5), 1);
        $targetPeak = round(max($baseVolume * 1.18, $targetDist * 3.4), 1);

        // Compute target weekly volumes monotonically (<= +8.5% per build week; gentle taper on last week if >= 4 weeks).
        $plannedVolumes = [];
        $plannedVolumes[1] = $baseVolume;
        $buildWeeks = $totalWeeks >= 4 ? $totalWeeks - 1 : $totalWeeks;

        for ($w = 2; $w <= $totalWeeks; $w++) {
            $prev = $plannedVolumes[$w - 1];
            if ($totalWeeks >= 4 && $w === $totalWeeks) {
                // Taper week: -12% volume reduction to freshen legs before target effort.
                $plannedVolumes[$w] = round($prev * 0.88, 1);
                continue;
            }
            $remainingSteps = max(1, $buildWeeks - ($w - 1));
            $desiredStep = ($targetPeak - $prev) / $remainingSteps;
            $maxAllowedStep = $prev * 0.085; // safely below the 10% ceiling even after rounding
            $next = $prev + min(max($prev * 0.04, $desiredStep), $maxAllowedStep);
            $plannedVolumes[$w] = round(min($next, $prev * 1.09), 1);
        }

        $weeks = [];
        $actualWeeklyVolumes = [];
        $maxIncreasePct = 0.0;

        for ($w = 1; $w <= $totalWeeks; $w++) {
            $progress = $totalWeeks > 1 ? ($w - 1) / ($totalWeeks - 1) : 1.0;
            $weekGoalPace = $currentPace + ($targetPace - $currentPace) * $progress;
            $isTaper = $totalWeeks >= 4 && $w === $totalWeeks;

            $days = $this->buildWeekDays($w, $totalWeeks, $plannedVolumes[$w], $weekGoalPace, $targetDist, $isTaper);

            // Guardrail: enforce strict <= 10% volume increase on actual rounded day sums.
            $weekSum = round(array_sum(array_map(fn ($d) => (float) ($d['target_distance_km'] ?? 0), $days)), 2);
            if ($w > 1) {
                $prevActual = $actualWeeklyVolumes[$w - 2];
                $ceiling = round($prevActual * self::MAX_WEEKLY_INCREASE_RATIO, 2);
                if ($weekSum > $ceiling) {
                    $excess = round($weekSum - $ceiling, 2);
                    foreach ($days as &$day) {
                        if ($day['session_type'] === 'easy' && $excess > 0) {
                            $trim = min($excess, max(0.0, $day['target_distance_km'] - 1.5));
                            $day['target_distance_km'] = round($day['target_distance_km'] - $trim, 2);
                            $day['target_duration_min'] = max(15, (int) round($day['target_distance_km'] * $day['target_pace']));
                            $excess = round($excess - $trim, 2);
                        }
                    }
                    unset($day);
                    $weekSum = round(array_sum(array_map(fn ($d) => (float) ($d['target_distance_km'] ?? 0), $days)), 2);
                }

                $pctChange = $prevActual > 0 ? round((($weekSum - $prevActual) / $prevActual) * 100, 1) : 0.0;
                $maxIncreasePct = max($maxIncreasePct, $pctChange);
            } else {
                $pctChange = 0.0;
            }

            $actualWeeklyVolumes[] = $weekSum;
            $weeks[] = [
                'week_number'       => $w,
                'total_distance_km' => $weekSum,
                'total_duration_min'=> array_sum(array_column($days, 'target_duration_min')),
                'volume_change_pct' => $pctChange,
                'is_taper'          => $isTaper,
                'days'              => $days,
            ];
        }

        return [
            'weeks'            => $weeks,
            'weekly_volumes'   => $actualWeeklyVolumes,
            'max_increase_pct' => round($maxIncreasePct, 1),
        ];
    }

    /**
     * Generate and persist a TrainingPlan + TrainingPlanDetail rows (+ optional linked SportIQ Goal).
     */
    public function generateForUser(User $user, array $input): TrainingPlan
    {
        $sportId = isset($input['sport_id'])
            ? (int) $input['sport_id']
            : (int) (Sport::where('slug', 'running')->value('id')
                ?? Sport::where('is_active', true)->orderBy('id')->value('id'));

        $parsed = $this->parseGoal($input['goal_description'] ?? null, $input);
        $schedule = $this->buildSchedule($parsed);

        $startDate = isset($input['start_date'])
            ? Carbon::parse($input['start_date'])->startOfDay()
            : Carbon::today();
        $endDate = $startDate->copy()->addWeeks($parsed['total_weeks'])->subDay();

        $explanation = $this->generateCoachingExplanation($parsed, $schedule);

        return DB::transaction(function () use ($user, $sportId, $input, $parsed, $schedule, $startDate, $endDate, $explanation) {
            $goalId = isset($input['goal_id']) ? (int) $input['goal_id'] : null;

            if ($goalId !== null) {
                $goal = Goal::where('user_id', $user->id)->whereKey($goalId)->first();
                $goalId = $goal?->id;
            } elseif (($input['link_goal'] ?? true) === true) {
                $totalPlanKm = round(array_sum($schedule['weekly_volumes']), 1);
                $usePaceGoal = $parsed['target_pace'] > 0 && $parsed['target_pace'] < $parsed['current_pace'];

                $goal = Goal::create([
                    'user_id'       => $user->id,
                    'sport_id'      => $sportId,
                    'title'         => mb_substr($parsed['goal_description'], 0, 150),
                    'target_metric' => $usePaceGoal ? 'target_pace' : 'distance_km',
                    'current_value' => 0,
                    'target_value'  => $usePaceGoal ? $parsed['target_pace'] : max(5.0, $totalPlanKm),
                    'deadline'      => $endDate->toDateString(),
                    'status'        => 'active',
                ]);
                $this->goals->evaluate($goal);
                $goalId = $goal->id;
            }

            $plan = TrainingPlan::create([
                'user_id'          => $user->id,
                'sport_id'         => $sportId,
                'goal_id'          => $goalId,
                'goal_description' => mb_substr($parsed['goal_description'], 0, 255),
                'start_date'       => $startDate->toDateString(),
                'end_date'         => $endDate->toDateString(),
                'total_weeks'      => $parsed['total_weeks'],
                'ai_explanation'   => $explanation,
                'status'           => 'active',
            ]);

            $rows = [];
            $now = now();
            foreach ($schedule['weeks'] as $week) {
                foreach ($week['days'] as $day) {
                    $rows[] = [
                        'training_plan_id'    => $plan->id,
                        'week_number'         => $day['week_number'],
                        'day_of_week'         => $day['day_of_week'],
                        'session_type'        => $day['session_type'],
                        'target_distance_km'  => $day['target_distance_km'],
                        'target_duration_min' => $day['target_duration_min'],
                        'target_pace'         => $day['target_pace'],
                        'instructions'        => $day['instructions'],
                        'is_completed'        => false,
                        'completed_at'        => null,
                        'workout_id'          => null,
                        'created_at'          => $now,
                        'updated_at'          => $now,
                    ];
                }
            }
            TrainingPlanDetail::insert($rows);

            return $plan->load(['sport', 'goal', 'details']);
        });
    }

    /**
     * Toggle a training plan detail's completion state, syncing a SportIQ workout & linked goal progress.
     *
     * @return array{detail: TrainingPlanDetail, plan: TrainingPlan, updated_goals: \Illuminate\Support\Collection}
     */
    public function toggleDetail(TrainingPlanDetail $detail): array
    {
        return DB::transaction(function () use ($detail) {
            $plan = $detail->plan()->with('goal')->firstOrFail();
            $completing = ! $detail->is_completed;
            $updatedGoals = collect();

            if ($completing) {
                $detail->is_completed = true;
                $detail->completed_at = now();

                if ($detail->session_type !== 'rest' && $detail->target_duration_min > 0) {
                    $workoutDate = $this->resolveWorkoutDate($plan, $detail);
                    $workout = Workout::create([
                        'user_id'          => $plan->user_id,
                        'sport_id'         => $plan->sport_id,
                        'workout_date'     => $workoutDate->toDateString(),
                        'workout_type'     => $detail->session_type,
                        'duration_minutes' => max(1, (int) $detail->target_duration_min),
                        'distance_km'      => $detail->target_distance_km && $detail->target_distance_km > 0 ? $detail->target_distance_km : null,
                        'notes'            => sprintf('Training Plan W%d D%d (%s)', $detail->week_number, $detail->day_of_week, $detail->session_type),
                    ]);
                    $detail->workout_id = $workout->id;
                }
            } else {
                $detail->is_completed = false;
                $detail->completed_at = null;
                if ($detail->workout_id) {
                    Workout::where('id', $detail->workout_id)->where('user_id', $plan->user_id)->delete();
                    $detail->workout_id = null;
                }
            }

            $detail->save();

            if ($detail->session_type !== 'rest') {
                $this->metrics->refreshForWorkoutChange($plan->user_id, (int) $plan->sport_id);
                $updatedGoals = $this->goals->syncActive($plan->user_id, (int) $plan->sport_id);
                if ($plan->goal) {
                    $this->goals->evaluate($plan->goal);
                    if (! $updatedGoals->contains('id', $plan->goal->id)) {
                        $updatedGoals->push($plan->goal);
                    }
                }
            }

            $remainingActive = TrainingPlanDetail::where('training_plan_id', $plan->id)
                ->where('session_type', '!=', 'rest')
                ->where('is_completed', false)
                ->count();
            $plan->status = $remainingActive === 0 ? 'completed' : 'active';
            $plan->save();

            return [
                'detail'        => $detail->fresh(),
                'plan'          => $plan->fresh(['sport', 'goal', 'details']),
                'updated_goals' => $updatedGoals->each(fn (Goal $g) => $g->loadMissing('sport')),
            ];
        });
    }

    /**
     * Generate natural-language coaching explanation using configured LLM API key if available,
     * falling back to a deterministic sports-science coaching breakdown.
     */
    public function generateCoachingExplanation(array $parsed, array $schedule): string
    {
        $prompt = $this->buildLlmPrompt($parsed, $schedule);

        if (! app()->environment('testing')) {
            $geminiKey = config('services.gemini.key');
            if (is_string($geminiKey) && $geminiKey !== '') {
                $text = $this->callGemini($geminiKey, $prompt);
                if ($text !== null) {
                    return $text;
                }
            }

            $openaiKey = config('services.openai.key');
            if (is_string($openaiKey) && $openaiKey !== '') {
                $text = $this->callOpenAi($openaiKey, $prompt);
                if ($text !== null) {
                    return $text;
                }
            }
        }

        return $this->deterministicExplanation($parsed, $schedule);
    }

    private function extractTimesFromText(string $raw, float $currentDist, float $targetDist): array
    {
        if ($raw === '') {
            return [round($currentDist * 7.0, 2), round($targetDist * 5.8, 2)];
        }

        // Split on arrow / transition markers if present (e.g. "5km 35 phút → 28 phút")
        $parts = preg_split('/(?:→|->|=>|\bto\b|\bđến\b)/iu', $raw);
        $extractMinutes = function (string $segment): ?float {
            // hh:mm or mm:ss? e.g. 1h55m or 35:00 or 35 phút / 35 min / 35m
            if (preg_match('/(\d+)\s*h\s*(\d+)\s*(?:m|p|phút|min)?/iu', $segment, $hm)) {
                return (float) $hm[1] * 60 + (float) $hm[2];
            }
            if (preg_match('/\b(\d{1,3}):([0-5]\d)\b/', $segment, $ms)) {
                return (float) $ms[1] + ((float) $ms[2] / 60.0);
            }
            if (preg_match('/(\d+(?:[.,]\d+)?)\s*(?:phút|phut|minutes|minute|mins|min|m|p)\b/iu', $segment, $m)) {
                return (float) str_replace(',', '.', $m[1]);
            }
            return null;
        };

        if (is_array($parts) && count($parts) >= 2) {
            $t1 = $extractMinutes($parts[0]);
            $t2 = $extractMinutes($parts[1]);
            if ($t1 !== null && $t2 !== null) {
                return [$t1, $t2];
            }
            if ($t2 !== null) {
                return [round($t2 * 1.20, 2), $t2];
            }
        }

        $single = $extractMinutes($raw);
        if ($single !== null) {
            return [round($single * 1.18, 2), $single];
        }

        return [round($currentDist * 7.0, 2), round($targetDist * 5.8, 2)];
    }

    /** @return list<array> */
    private function buildWeekDays(
        int $weekNumber,
        int $totalWeeks,
        float $weeklyVolume,
        float $weekGoalPace,
        float $targetDist,
        bool $isTaper,
    ): array {
        $days = [];
        $easyPace = round($weekGoalPace * 1.18, 2);
        $longPace = round($weekGoalPace * 1.12, 2);
        $intervalPace = round($weekGoalPace * 0.93, 2);

        foreach (self::WEEKLY_TEMPLATE as $dow => $tpl) {
            $type = $tpl['type'];
            if ($type === 'rest') {
                $days[] = [
                    'week_number'         => $weekNumber,
                    'day_of_week'         => $dow,
                    'session_type'        => 'rest',
                    'target_distance_km'  => 0.0,
                    'target_duration_min' => 0,
                    'target_pace'         => null,
                    'instructions'        => $dow === 1
                        ? 'Complete rest & light mobility stretching (10-15 min) after Sunday long run.'
                        : 'Mid-week recovery rest day: hydrate, sleep 7-8h, optional foam rolling.',
                ];
                continue;
            }

            $dist = round(max(2.0, $weeklyVolume * $tpl['share']), 2);
            $pace = match ($type) {
                'interval' => $intervalPace,
                'long'     => $longPace,
                default    => $easyPace,
            };
            $duration = max(15, (int) round($dist * $pace));

            $instructions = $this->sessionInstructions($type, $dist, $pace, $weekNumber, $totalWeeks, $targetDist, $isTaper);

            $days[] = [
                'week_number'         => $weekNumber,
                'day_of_week'         => $dow,
                'session_type'        => $type,
                'target_distance_km'  => $dist,
                'target_duration_min' => $duration,
                'target_pace'         => $pace,
                'instructions'        => $instructions,
            ];
        }

        return $days;
    }

    private function sessionInstructions(
        string $type,
        float $dist,
        float $pace,
        int $week,
        int $totalWeeks,
        float $targetDist,
        bool $isTaper,
    ): string {
        $paceLabel = $this->formatPace($pace);

        return match ($type) {
            'interval' => $isTaper
                ? sprintf('Taper sharpener: 1km warm-up, 4 x 400m at %s/km with 90s jog recovery, 1km cool-down (total %.1f km).', $paceLabel, $dist)
                : sprintf('Speed block (Week %d/%d): 10m warm-up, %d x 400m at %s/km (90s easy jog recovery), 10m cool-down (total %.1f km).', $week, $totalWeeks, min(8, 4 + intdiv($week, 2)), $paceLabel, $dist),
            'long' => ($week === $totalWeeks)
                ? sprintf('Goal simulation / endurance check: %.1f km steady effort aiming near %s/km race rhythm.', min($dist, max($targetDist, $dist)), $paceLabel)
                : sprintf('Aerobic long run: %.1f km at conversational %s/km pace. Focus on relaxed cadence and steady breathing.', $dist, $paceLabel),
            default => sprintf('Easy aerobic run: %.1f km at relaxed %s/km pace (RPE 3-4/10). Keep heart rate in Zone 2.', $dist, $paceLabel),
        };
    }

    private function resolveWorkoutDate(TrainingPlan $plan, TrainingPlanDetail $detail): Carbon
    {
        $offset = (($detail->week_number - 1) * 7) + ($detail->day_of_week - 1);
        $plannedDate = $plan->start_date->copy()->addDays($offset);

        // Keep within linked goal evaluation window so GoalService counts completed workouts immediately.
        if ($plan->goal) {
            $from = ($plan->goal->created_at ?? Carbon::today())->copy()->startOfDay();
            $to = $plan->goal->deadline->copy()->startOfDay();
            if ($plannedDate->lt($from)) {
                return Carbon::today()->lte($to) ? Carbon::today() : $to;
            }
            if ($plannedDate->gt($to)) {
                return $to;
            }
        }

        return $plannedDate;
    }

    private function deterministicExplanation(array $parsed, array $schedule): string
    {
        $curPace = $this->formatPace($parsed['current_pace']);
        $tgtPace = $this->formatPace($parsed['target_pace']);
        $startVol = $schedule['weekly_volumes'][0] ?? 0;
        $peakVol = max($schedule['weekly_volumes'] ?: [0]);

        return sprintf(
            "Goal Breakdown: %s\n"
            . "• Baseline -> Target: %.1f km in %.0f min (%s/km) progressing to %.1f km in %.0f min (%s/km) over %d weeks.\n"
            . "• Progressive Overload (<= 10%% Rule): Weekly volume builds safely from %.1f km in Week 1 to a %.1f km peak with a maximum week-over-week jump of %.1f%% (strictly <= 10%%) to protect joints and tendons.\n"
            . "• Session Structure (80/20 Polarized): Each week alternates Easy Zone-2 runs (aerobic base), one mid-week Interval session (VO2max & speed at %s/km), and one weekend Long run (endurance), separated by 2 mandatory Rest days (Monday & Thursday) for muscular supercompensation.",
            $parsed['goal_description'],
            $parsed['current_distance_km'],
            $parsed['current_time_min'],
            $curPace,
            $parsed['target_distance_km'],
            $parsed['target_time_min'],
            $tgtPace,
            $parsed['total_weeks'],
            $startVol,
            $peakVol,
            $schedule['max_increase_pct'],
            $this->formatPace(round($parsed['target_pace'] * 0.93, 2)),
        );
    }

    private function buildLlmPrompt(array $parsed, array $schedule): string
    {
        return sprintf(
            'You are an endurance running coach. Write a concise 3-bullet coaching explanation for an athlete with goal "%s" (%d weeks, baseline pace %s/km -> target %s/km, weekly volumes %s km, max weekly increase %.1f%% <= 10%%). Explain why easy, interval, long, and mandatory rest days are sequenced this way.',
            $parsed['goal_description'],
            $parsed['total_weeks'],
            $this->formatPace($parsed['current_pace']),
            $this->formatPace($parsed['target_pace']),
            implode(', ', $schedule['weekly_volumes']),
            $schedule['max_increase_pct'],
        );
    }

    private function callGemini(string $apiKey, string $prompt): ?string
    {
        try {
            $model = config('services.gemini.model', 'gemini-2.0-flash');
            $res = Http::timeout(8)->post(
                "https://generativelanguage.googleapis.com/v1beta/models/{$model}:generateContent?key={$apiKey}",
                ['contents' => [['parts' => [['text' => $prompt]]]]],
            );
            if ($res->successful()) {
                $text = data_get($res->json(), 'candidates.0.content.parts.0.text');
                return is_string($text) && trim($text) !== '' ? trim($text) : null;
            }
        } catch (\Throwable) {
            return null;
        }
        return null;
    }

    private function callOpenAi(string $apiKey, string $prompt): ?string
    {
        try {
            $res = Http::timeout(8)
                ->withToken($apiKey)
                ->post('https://api.openai.com/v1/chat/completions', [
                    'model'    => config('services.openai.model', 'gpt-4o-mini'),
                    'messages' => [
                        ['role' => 'system', 'content' => 'You are a concise, science-based running coach.'],
                        ['role' => 'user', 'content' => $prompt],
                    ],
                    'max_tokens' => 300,
                ]);
            if ($res->successful()) {
                $text = data_get($res->json(), 'choices.0.message.content');
                return is_string($text) && trim($text) !== '' ? trim($text) : null;
            }
        } catch (\Throwable) {
            return null;
        }
        return null;
    }

    private function formatPace(float $minPerKm): string
    {
        $totalSec = (int) round($minPerKm * 60);
        return sprintf('%d:%02d', intdiv($totalSec, 60), $totalSec % 60);
    }
}
