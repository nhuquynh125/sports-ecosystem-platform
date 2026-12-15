<?php

namespace App\Services;

use App\Models\Goal;
use App\Models\PerformanceMetric;
use App\Models\Workout;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

class SportIQService
{
    /** Pace is averaged over the last N days (run-like sessions with a distance). */
    public const PACE_WINDOW_DAYS = 30;

    /** weekly_distance_km is a rolling window ending today. */
    public const WEEKLY_WINDOW_DAYS = 7;

    /**
     * Call after a workout was created/deleted: refreshes the row of that sport and the overall row.
     *
     * @return array{sport: PerformanceMetric, overall: PerformanceMetric}
     */
    public function refreshForWorkoutChange(int $userId, int $sportId): array
    {
        return [
            'sport' => $this->recalculateMetrics($userId, $sportId),
            'overall' => $this->recalculateMetrics($userId, null),
        ];
    }

    /**
     * Recomputes avg_pace_min_per_km and weekly_distance_km from the workouts table.
     * matches_played / wins / goals_or_points / elo_rating come from SportArena / SportHub results
     * and are left untouched.
     *
     * $sportId = null => overall row over every sport.
     */
    public function recalculateMetrics(int $userId, ?int $sportId): PerformanceMetric
    {
        $today = Carbon::today();
        $base = fn () => Workout::query()
            ->where('user_id', $userId)
            ->when($sportId, fn ($q) => $q->where('sport_id', $sportId))
            ->whereDate('workout_date', '<=', $today->toDateString());

        $weeklyKm = (float) $base()
            ->whereDate('workout_date', '>=', $today->copy()->subDays(self::WEEKLY_WINDOW_DAYS - 1)->toDateString())
            ->sum('distance_km');

        $paceRow = $base()
            ->whereIn('workout_type', Workout::PACE_TYPES)
            ->where('distance_km', '>', 0)
            ->whereDate('workout_date', '>=', $today->copy()->subDays(self::PACE_WINDOW_DAYS - 1)->toDateString())
            ->selectRaw('SUM(duration_minutes) as minutes, SUM(distance_km) as km')
            ->first();

        $km = (float) ($paceRow?->km ?? 0);
        $avgPace = $km > 0 ? round(((float) $paceRow->minutes) / $km, 2) : null;

        $metric = PerformanceMetric::firstOrNew(['user_id' => $userId, 'sport_id' => $sportId]);
        if (! $metric->exists) {
            $metric->matches_played = 0;
            $metric->wins = 0;
            $metric->goals_or_points = 0;
            $metric->elo_rating = 1000;
        }
        $metric->weekly_distance_km = round($weeklyKm, 2);
        $metric->avg_pace_min_per_km = $avgPace;
        $metric->save();

        return $metric;
    }

    /**
     * Re-evaluates every ACTIVE goal of this user and sport after a workout was added/removed.
     * Returns only the goals whose current_value or status actually changed.
     */
    public function syncActiveGoals(int $userId, int $sportId): Collection
    {
        return Goal::query()
            ->where('user_id', $userId)
            ->where('sport_id', $sportId)
            ->where('status', 'active')
            ->get()
            ->map(fn (Goal $goal) => $this->evaluateGoal($goal))
            ->filter(fn (Goal $goal) => $goal->wasChanged())
            ->values();
    }

    /** Active goals whose deadline has passed become completed (if reached) or expired. */
    public function expireOverdueGoals(int $userId): void
    {
        Goal::query()
            ->where('user_id', $userId)
            ->where('status', 'active')
            ->whereDate('deadline', '<', Carbon::today()->toDateString())
            ->get()
            ->each(fn (Goal $goal) => $this->evaluateGoal($goal));
    }

    /** Recomputes current_value and status from scratch and saves the goal. */
    public function evaluateGoal(Goal $goal): Goal
    {
        $current = $this->currentGoalValue($goal);
        $target = (float) $goal->target_value;

        $reached = in_array($goal->target_metric, Goal::LOWER_IS_BETTER, true)
            ? ($current > 0 && $current <= $target)
            : $current >= $target;

        $goal->current_value = $current;
        $goal->status = $reached
            ? 'completed'
            : ($goal->deadline->copy()->startOfDay()->lt(Carbon::today()) ? 'expired' : 'active');
        $goal->save();

        return $goal;
    }

    /**
     * Progress counts workouts of the goal's sport dated between the goal's creation day and its deadline.
     */
    public function currentGoalValue(Goal $goal): float
    {
        $today = Carbon::today();
        $deadline = $goal->deadline->copy()->startOfDay();
        $from = ($goal->created_at ?? $today)->copy()->startOfDay();

        $base = fn () => Workout::query()
            ->where('user_id', $goal->user_id)
            ->where('sport_id', $goal->sport_id);
        $inWindow = fn () => $base()
            ->whereDate('workout_date', '>=', $from->toDateString())
            ->whereDate('workout_date', '<=', $deadline->toDateString());

        return match ($goal->target_metric) {
            'distance_km' => round((float) $inWindow()->sum('distance_km'), 2),
            'target_time_min' => (float) $inWindow()->sum('duration_minutes'),
            'weekly_sessions' => (float) $this->sessionsInLastWeek($base(), $today->lt($deadline) ? $today : $deadline),
            'target_pace' => $this->bestPace($inWindow()),
            default => 0.0,
        };
    }

    private function sessionsInLastWeek(Builder $query, Carbon $end): int
    {
        return $query
            ->whereDate('workout_date', '>=', $end->copy()->subDays(6)->toDateString())
            ->whereDate('workout_date', '<=', $end->toDateString())
            ->count();
    }

    private function bestPace(Builder $query): float
    {
        $row = $query
            ->whereIn('workout_type', Workout::PACE_TYPES)
            ->where('distance_km', '>', 0)
            ->selectRaw('MIN(duration_minutes / distance_km) as best')
            ->first();

        return round((float) ($row?->best ?? 0), 2);
    }
}
