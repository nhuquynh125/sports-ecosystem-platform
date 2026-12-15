<?php

namespace App\Http\Controllers;

use App\Models\Goal;
use App\Models\PerformanceMetric;
use App\Models\Workout;
use App\Services\SportIQService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

class SportIQController extends Controller
{
    private const TREND_LIMIT = 30;

    private const WEEKS = 8;

    private const DEFAULT_PAGE_SIZE = 20;

    public function __construct(private readonly SportIQService $sportIQ) {}

    /** GET /sportiq/summary[?sport_id=] */
    public function summary(Request $request): JsonResponse
    {
        $user = $request->user();
        $data = $request->validate(['sport_id' => ['nullable', 'integer', 'exists:sports,id']]);
        $sportId = isset($data['sport_id']) ? (int) $data['sport_id'] : null;

        $this->sportIQ->expireOverdueGoals($user->id);
        $metrics = $this->sportIQ->recalculateMetrics($user->id, $sportId);

        $workouts = fn () => Workout::query()
            ->where('user_id', $user->id)
            ->when($sportId, fn ($q) => $q->where('sport_id', $sportId));
        $today = Carbon::today();

        // Pace trend: min/km per run-like workout, oldest -> newest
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
                'workout_id' => $w->id,
                'date' => $w->workout_date->toDateString(),
                'sport_id' => $w->sport_id,
                'workout_type' => $w->workout_type,
                'distance_km' => $w->distance_km,
                'duration_minutes' => $w->duration_minutes,
                'pace_min_per_km' => $w->pace_min_per_km,
            ]);

        // Weekly volume: last 8 ISO weeks (Mon-Sun), zero-filled
        $firstWeek = $today->copy()->startOfWeek()->subWeeks(self::WEEKS - 1);
        $rows = $workouts()
            ->whereDate('workout_date', '>=', $firstWeek->toDateString())
            ->get(['workout_date', 'distance_km', 'duration_minutes']);
        $byWeek = $rows->groupBy(fn (Workout $w) => $w->workout_date->copy()->startOfWeek()->toDateString());

        $weeklyVolume = collect(range(0, self::WEEKS - 1))->map(function (int $i) use ($firstWeek, $byWeek) {
            $start = $firstWeek->copy()->addWeeks($i);
            $items = $byWeek->get($start->toDateString(), collect());

            return [
                'week_start' => $start->toDateString(),
                'week_end' => $start->copy()->endOfWeek()->toDateString(),
                'distance_km' => round((float) $items->sum('distance_km'), 2),
                'duration_minutes' => (int) $items->sum('duration_minutes'),
                'sessions' => $items->count(),
            ];
        })->values();

        // Rest days: days without any workout in the last 14 / 30 days (today included)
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
            'sport_id' => $sportId,
            'metrics' => self::formatMetric($metrics),
            'by_sport' => $bySport->map(fn (PerformanceMetric $m) => self::formatMetric($m))->values(),
            'pace_trend' => $paceTrend,
            'weekly_volume' => $weeklyVolume,
            'rest_days' => [
                'last_14_days' => ['window_days' => 14, 'training_days' => $trained14, 'rest_days' => 14 - $trained14],
                'last_30_days' => ['window_days' => 30, 'training_days' => $trained30, 'rest_days' => 30 - $trained30],
            ],
        ]);
    }

    /** GET /sportiq/workouts[?sport_id=&workout_type=&from=&to=&page=&page_size=] */
    public function workouts(Request $request): JsonResponse
    {
        $user = $request->user();
        $q = $request->validate([
            'sport_id' => ['nullable', 'integer', 'exists:sports,id'],
            'workout_type' => ['nullable', Rule::in(Workout::TYPES)],
            'from' => ['nullable', 'date_format:Y-m-d'],
            'to' => ['nullable', 'date_format:Y-m-d'],
            'page' => ['nullable', 'integer', 'min:1'],
            'page_size' => ['nullable', 'integer', 'between:1,100'],
        ]);
        $page = (int) ($q['page'] ?? 1);
        $pageSize = (int) ($q['page_size'] ?? self::DEFAULT_PAGE_SIZE);

        $paginator = Workout::query()
            ->where('user_id', $user->id)
            ->when(! empty($q['sport_id']), fn ($query) => $query->where('sport_id', (int) $q['sport_id']))
            ->when(! empty($q['workout_type']), fn ($query) => $query->where('workout_type', $q['workout_type']))
            ->when(! empty($q['from']), fn ($query) => $query->whereDate('workout_date', '>=', $q['from']))
            ->when(! empty($q['to']), fn ($query) => $query->whereDate('workout_date', '<=', $q['to']))
            ->with('sport')
            ->orderByDesc('workout_date')
            ->orderByDesc('id')
            ->paginate($pageSize, ['*'], 'page', $page);

        return response()->json([
            'items' => $paginator->getCollection()->map(fn (Workout $w) => self::formatWorkout($w))->values(),
            'total' => $paginator->total(),
            'page' => $paginator->currentPage(),
            'page_size' => $paginator->perPage(),
        ]);
    }

    /** POST /sportiq/workouts */
    public function storeWorkout(Request $request): JsonResponse
    {
        $user = $request->user();
        $data = $request->validate([
            'sport_id' => ['required', 'integer', 'exists:sports,id'],
            // `tomorrow` tolerates clients ahead of the UTC server clock (e.g. Vietnam, UTC+7).
            'workout_date' => ['required', 'date_format:Y-m-d', 'before_or_equal:tomorrow'],
            'workout_type' => ['required', Rule::in(Workout::TYPES)],
            'duration_minutes' => ['required', 'integer', 'between:1,1440'],
            'distance_km' => ['nullable', 'numeric', 'gt:0', 'max:1000'],
            'calories' => ['nullable', 'integer', 'between:0,20000'],
            'avg_heart_rate' => ['nullable', 'integer', 'between:30,250'],
            'notes' => ['nullable', 'string', 'max:2000'],
        ]);

        [$workout, $metrics, $changedGoals] = DB::transaction(function () use ($user, $data) {
            $workout = Workout::create($data + ['user_id' => $user->id]);

            return [
                $workout,
                $this->sportIQ->refreshForWorkoutChange($user->id, (int) $workout->sport_id),
                $this->sportIQ->syncActiveGoals($user->id, (int) $workout->sport_id),
            ];
        });

        $workout->load('sport');
        $changedGoals->each(fn (Goal $goal) => $goal->loadMissing('sport'));

        return response()->json([
            'workout' => self::formatWorkout($workout),
            'metrics' => [
                'sport' => self::formatMetric($metrics['sport']),
                'overall' => self::formatMetric($metrics['overall']),
            ],
            'updated_goals' => $changedGoals->map(fn (Goal $g) => self::formatGoal($g))->values(),
        ], 201);
    }

    /** DELETE /sportiq/workouts/{id} */
    public function destroyWorkout(Request $request, string $id): JsonResponse
    {
        $user = $request->user();

        $workout = ctype_digit($id)
            ? Workout::query()->where('user_id', $user->id)->whereKey((int) $id)->first()
            : null;
        if (! $workout) {
            return response()->json(['detail' => 'Workout not found'], 404);
        }

        $sportId = (int) $workout->sport_id;

        [$metrics, $changedGoals] = DB::transaction(function () use ($workout, $user, $sportId) {
            $workout->delete();

            return [
                $this->sportIQ->refreshForWorkoutChange($user->id, $sportId),
                $this->sportIQ->syncActiveGoals($user->id, $sportId),
            ];
        });

        $changedGoals->each(fn (Goal $goal) => $goal->loadMissing('sport'));

        return response()->json([
            'detail' => 'Workout deleted',
            'metrics' => [
                'sport' => self::formatMetric($metrics['sport']),
                'overall' => self::formatMetric($metrics['overall']),
            ],
            'updated_goals' => $changedGoals->map(fn (Goal $g) => self::formatGoal($g))->values(),
        ]);
    }

    /** GET /sportiq/goals[?status=&sport_id=&page=&page_size=] */
    public function goals(Request $request): JsonResponse
    {
        $user = $request->user();
        $q = $request->validate([
            'status' => ['nullable', Rule::in(Goal::STATUSES)],
            'sport_id' => ['nullable', 'integer', 'exists:sports,id'],
            'page' => ['nullable', 'integer', 'min:1'],
            'page_size' => ['nullable', 'integer', 'between:1,100'],
        ]);
        $page = (int) ($q['page'] ?? 1);
        $pageSize = (int) ($q['page_size'] ?? self::DEFAULT_PAGE_SIZE);

        Goal::query()
            ->where('user_id', $user->id)
            ->where('status', 'active')
            ->get()
            ->each(fn (Goal $goal) => $this->sportIQ->evaluateGoal($goal));

        $paginator = Goal::query()
            ->where('user_id', $user->id)
            ->when(! empty($q['status']), fn ($query) => $query->where('status', $q['status']))
            ->when(! empty($q['sport_id']), fn ($query) => $query->where('sport_id', (int) $q['sport_id']))
            ->with('sport')
            ->orderByRaw("CASE status WHEN 'active' THEN 0 ELSE 1 END")
            ->orderBy('deadline')
            ->orderByDesc('id')
            ->paginate($pageSize, ['*'], 'page', $page);

        return response()->json([
            'items' => $paginator->getCollection()->map(fn (Goal $g) => self::formatGoal($g))->values(),
            'total' => $paginator->total(),
            'page' => $paginator->currentPage(),
            'page_size' => $paginator->perPage(),
        ]);
    }

    /** POST /sportiq/goals */
    public function storeGoal(Request $request): JsonResponse
    {
        $user = $request->user();
        $data = $request->validate([
            'sport_id' => ['required', 'integer', 'exists:sports,id'],
            'title' => ['required', 'string', 'min:2', 'max:150'],
            'target_metric' => ['required', Rule::in(Goal::METRICS)],
            'target_value' => ['required', 'numeric', 'gt:0', 'max:100000'],
            'deadline' => ['required', 'date_format:Y-m-d', 'after_or_equal:today'],
        ]);

        $goal = Goal::create($data + [
            'user_id' => $user->id,
            'current_value' => 0,
            'status' => 'active',
        ]);

        $this->sportIQ->evaluateGoal($goal);
        $goal->load('sport');

        return response()->json(self::formatGoal($goal), 201);
    }

    /** PATCH /sportiq/goals/{id} */
    public function updateGoal(Request $request, string $id): JsonResponse
    {
        $user = $request->user();
        $data = $request->validate([
            'title' => ['sometimes', 'string', 'min:2', 'max:150'],
            'target_value' => ['sometimes', 'numeric', 'gt:0', 'max:100000'],
            'deadline' => ['sometimes', 'date_format:Y-m-d', 'after_or_equal:today'],
        ]);

        $goal = $this->findOwnedGoal($id, $user->id);
        if (! $goal) {
            return response()->json(['detail' => 'Goal not found'], 404);
        }
        if ($goal->status !== 'active') {
            return response()->json(['detail' => 'Only active goals can be updated'], 409);
        }

        $goal->fill($data);
        $this->sportIQ->evaluateGoal($goal);
        $goal->load('sport');

        return response()->json(self::formatGoal($goal));
    }

    /** DELETE /sportiq/goals/{id} */
    public function destroyGoal(Request $request, string $id): JsonResponse
    {
        $user = $request->user();

        $goal = $this->findOwnedGoal($id, $user->id);
        if (! $goal) {
            return response()->json(['detail' => 'Goal not found'], 404);
        }
        $goal->delete();

        return response()->json(['detail' => 'Goal deleted']);
    }

    public static function formatMetric(PerformanceMetric $m): array
    {
        return [
            'id' => $m->id,
            'user_id' => $m->user_id,
            'sport_id' => $m->sport_id,
            'sport' => $m->relationLoaded('sport') && $m->sport ? [
                'id' => $m->sport->id, 'name' => $m->sport->name, 'slug' => $m->sport->slug,
            ] : null,
            'matches_played' => $m->matches_played,
            'wins' => $m->wins,
            'goals_or_points' => $m->goals_or_points,
            'avg_pace_min_per_km' => $m->avg_pace_min_per_km,
            'weekly_distance_km' => $m->weekly_distance_km,
            'elo_rating' => $m->elo_rating,
            'updated_at' => $m->updated_at?->toIso8601String(),
        ];
    }

    public static function formatWorkout(Workout $w): array
    {
        return [
            'id' => $w->id,
            'user_id' => $w->user_id,
            'sport_id' => $w->sport_id,
            'sport' => $w->relationLoaded('sport') && $w->sport ? [
                'id' => $w->sport->id, 'name' => $w->sport->name, 'slug' => $w->sport->slug,
            ] : null,
            'workout_date' => $w->workout_date?->toDateString(),
            'workout_type' => $w->workout_type,
            'duration_minutes' => $w->duration_minutes,
            'distance_km' => $w->distance_km,
            'pace_min_per_km' => $w->pace_min_per_km,
            'calories' => $w->calories,
            'avg_heart_rate' => $w->avg_heart_rate,
            'notes' => $w->notes,
            'created_at' => $w->created_at?->toIso8601String(),
            'updated_at' => $w->updated_at?->toIso8601String(),
        ];
    }

    public static function formatGoal(Goal $g): array
    {
        $target = (float) $g->target_value;
        $current = (float) $g->current_value;

        if (in_array($g->target_metric, Goal::LOWER_IS_BETTER, true)) {
            $pct = ($current > 0 && $target > 0) ? min(100, $target / $current * 100) : 0;
        } else {
            $pct = $target > 0 ? min(100, $current / $target * 100) : 0;
        }

        return [
            'id' => $g->id,
            'user_id' => $g->user_id,
            'sport_id' => $g->sport_id,
            'sport' => $g->relationLoaded('sport') && $g->sport ? [
                'id' => $g->sport->id, 'name' => $g->sport->name, 'slug' => $g->sport->slug,
            ] : null,
            'title' => $g->title,
            'target_metric' => $g->target_metric,
            'current_value' => $current,
            'target_value' => $target,
            'progress_pct' => round($pct, 1),
            'deadline' => $g->deadline?->toDateString(),
            'status' => $g->status,
            'created_at' => $g->created_at?->toIso8601String(),
            'updated_at' => $g->updated_at?->toIso8601String(),
        ];
    }

    private function findOwnedGoal(string $id, int $userId): ?Goal
    {
        if (! ctype_digit($id)) {
            return null;
        }

        return Goal::query()->where('user_id', $userId)->whereKey((int) $id)->first();
    }
}
