<?php
namespace App\Http\Controllers\SportIQ;

use App\Http\Controllers\Concerns\ResolvesAuthUser;
use App\Http\Controllers\Controller;
use App\Http\Resources\SportIQ\PerformanceMetricResource;
use App\Models\PerformanceMetric;
use App\Models\Workout;
use App\Services\SportIQ\GoalService;
use App\Services\SportIQ\MetricsService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;

class SummaryController extends Controller
{
    use ResolvesAuthUser;

    private const TREND_LIMIT = 30;
    private const WEEKS = 8;

    public function __construct(private MetricsService $metrics, private GoalService $goals) {}

    /** GET /sportiq/summary[?sport_id=] */
    public function show(Request $request): JsonResponse
    {
        $user = $this->authUser();
        $data = $request->validate(['sport_id' => ['nullable', 'integer', 'exists:sports,id']]);
        $sportId = isset($data['sport_id']) ? (int) $data['sport_id'] : null;

        $this->goals->expireOverdue($user->id);
        // Rolling values (weekly km, 30-day pace) go stale as days pass, so refresh them on read.
        $metrics = $this->metrics->recalculate($user->id, $sportId);

        $workouts = fn () => Workout::query()
            ->where('user_id', $user->id)
            ->when($sportId, fn ($q) => $q->where('sport_id', $sportId));
        $today = Carbon::today();

        // --- pace trend: min/km per run-like workout, oldest -> newest -------------------------
        $paceTrend = $workouts()
            ->whereIn('workout_type', Workout::PACE_TYPES)
            ->where('distance_km', '>', 0)
            ->where('duration_minutes', '>', 0)
            ->orderByDesc('workout_date')->orderByDesc('id')
            ->limit(self::TREND_LIMIT)
            ->get()
            ->reverse()
            ->values()
            ->map(fn (Workout $w) => [
                'workout_id'       => $w->id,
                'date'             => $w->workout_date->toDateString(),
                'sport_id'         => $w->sport_id,
                'workout_type'     => $w->workout_type,
                'distance_km'      => $w->distance_km,
                'duration_minutes' => $w->duration_minutes,
                'pace_min_per_km'  => $w->pace_min_per_km,
            ]);

        // --- weekly volume: last 8 ISO weeks (Mon-Sun), zero-filled ---------------------------
        $firstWeek = $today->copy()->startOfWeek()->subWeeks(self::WEEKS - 1);
        $rows = $workouts()
            ->whereDate('workout_date', '>=', $firstWeek->toDateString())
            ->get(['workout_date', 'distance_km', 'duration_minutes']);
        $byWeek = $rows->groupBy(fn (Workout $w) => $w->workout_date->copy()->startOfWeek()->toDateString());

        $weeklyVolume = collect(range(0, self::WEEKS - 1))->map(function (int $i) use ($firstWeek, $byWeek) {
            $start = $firstWeek->copy()->addWeeks($i);
            $items = $byWeek->get($start->toDateString(), collect());
            return [
                'week_start'       => $start->toDateString(),
                'week_end'         => $start->copy()->endOfWeek()->toDateString(),
                'distance_km'      => round((float) $items->sum('distance_km'), 2),
                'duration_minutes' => (int) $items->sum('duration_minutes'),
                'sessions'         => $items->count(),
            ];
        })->values();

        // --- rest days: days without any workout in the last 14 / 30 days (today included) ----
        $trainedDates = $workouts()
            ->whereDate('workout_date', '>=', $today->copy()->subDays(29)->toDateString())
            ->whereDate('workout_date', '<=', $today->toDateString())
            ->get(['workout_date'])
            ->map(fn (Workout $w) => $w->workout_date->toDateString())
            ->unique()
            ->values();
        $cut14 = $today->copy()->subDays(13)->toDateString();
        $trained14 = $trainedDates->filter(fn (string $d) => $d >= $cut14)->count();
        $trained30 = $trainedDates->count();

        $bySport = PerformanceMetric::query()
            ->where('user_id', $user->id)
            ->whereNotNull('sport_id')
            ->with('sport')
            ->orderBy('sport_id')
            ->get();

        return response()->json([
            'sport_id'      => $sportId,
            'metrics'       => (new PerformanceMetricResource($metrics))->resolve(),
            'by_sport'      => PerformanceMetricResource::collection($bySport)->resolve(),
            'pace_trend'    => $paceTrend,
            'weekly_volume' => $weeklyVolume,
            'rest_days'     => [
                'last_14_days' => ['window_days' => 14, 'training_days' => $trained14, 'rest_days' => 14 - $trained14],
                'last_30_days' => ['window_days' => 30, 'training_days' => $trained30, 'rest_days' => 30 - $trained30],
            ],
        ]);
    }
}
