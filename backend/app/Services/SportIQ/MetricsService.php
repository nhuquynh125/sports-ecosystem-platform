<?php
namespace App\Services\SportIQ;

use App\Models\PerformanceMetric;
use App\Models\Workout;
use Illuminate\Support\Carbon;

class MetricsService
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
            'sport'   => $this->recalculate($userId, $sportId),
            'overall' => $this->recalculate($userId, null),
        ];
    }

    /**
     * Recomputes avg_pace_min_per_km and weekly_distance_km from the workouts table.
     * matches_played / wins / goals_or_points / elo_rating are NOT derived from workouts
     * (they will come from SportArena results) and are left untouched.
     *
     * $sportId = null  =>  overall row over every sport.
     */
    public function recalculate(int $userId, ?int $sportId): PerformanceMetric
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
}
