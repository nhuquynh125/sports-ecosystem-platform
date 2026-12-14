<?php
namespace App\Services\SportIQ;

use App\Models\Goal;
use App\Models\Workout;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

class GoalService
{
    /**
     * Re-evaluates every ACTIVE goal of this user and sport after a workout was added/removed.
     * Returns only the goals whose current_value or status actually changed.
     */
    public function syncActive(int $userId, int $sportId): Collection
    {
        return Goal::query()
            ->where('user_id', $userId)
            ->where('sport_id', $sportId)
            ->where('status', 'active')
            ->get()
            ->map(fn (Goal $goal) => $this->evaluate($goal))
            ->filter(fn (Goal $goal) => $goal->wasChanged())
            ->values();
    }

    /** Active goals whose deadline has passed become completed (if reached) or expired. */
    public function expireOverdue(int $userId): void
    {
        Goal::query()
            ->where('user_id', $userId)
            ->where('status', 'active')
            ->whereDate('deadline', '<', Carbon::today()->toDateString())
            ->get()
            ->each(fn (Goal $goal) => $this->evaluate($goal));
    }

    /** Recomputes current_value and status from scratch and saves the goal. */
    public function evaluate(Goal $goal): Goal
    {
        $current = $this->currentValue($goal);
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
     *  - distance_km      : total km
     *  - target_time_min  : total training minutes
     *  - weekly_sessions  : sessions in the 7 days ending today (or at the deadline once passed)
     *  - target_pace      : best (lowest) min/km of a run-like session; lower is better
     */
    public function currentValue(Goal $goal): float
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
            'distance_km'     => round((float) $inWindow()->sum('distance_km'), 2),
            'target_time_min' => (float) $inWindow()->sum('duration_minutes'),
            'weekly_sessions' => (float) $this->sessionsInLastWeek($base(), $today->lt($deadline) ? $today : $deadline),
            'target_pace'     => $this->bestPace($inWindow()),
            default           => 0.0,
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
