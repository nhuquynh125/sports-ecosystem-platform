<?php

namespace App\Http\Controllers;

use App\Models\TrainingPlan;
use App\Models\TrainingPlanDetail;
use App\Services\TrainingPlanService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class TrainingPlanController extends Controller
{
    private const DEFAULT_PAGE_SIZE = 10;

    public function __construct(private readonly TrainingPlanService $plans) {}

    /** GET /sportiq/training-plans */
    public function index(Request $request): JsonResponse
    {
        $user = $request->user();
        $q = $request->validate([
            'status' => ['nullable', 'in:active,completed,paused,archived'],
            'sport_id' => ['nullable', 'integer', 'exists:sports,id'],
            'page' => ['nullable', 'integer', 'min:1'],
            'page_size' => ['nullable', 'integer', 'between:1,50'],
        ]);

        $page = (int) ($q['page'] ?? 1);
        $pageSize = (int) ($q['page_size'] ?? self::DEFAULT_PAGE_SIZE);

        $paginator = TrainingPlan::query()
            ->where('user_id', $user->id)
            ->when(! empty($q['status']), fn ($query) => $query->where('status', $q['status']))
            ->when(! empty($q['sport_id']), fn ($query) => $query->where('sport_id', (int) $q['sport_id']))
            ->with(['sport', 'goal.sport', 'details'])
            ->orderByDesc('id')
            ->paginate($pageSize, ['*'], 'page', $page);

        return response()->json([
            'items' => $paginator->getCollection()->map(fn (TrainingPlan $p) => self::formatPlan($p))->values(),
            'total' => $paginator->total(),
            'page' => $paginator->currentPage(),
            'page_size' => $paginator->perPage(),
        ]);
    }

    /** POST /sportiq/training-plans/generate */
    public function generate(Request $request): JsonResponse
    {
        $user = $request->user();
        $data = $request->validate([
            'sport_id' => ['nullable', 'integer', 'exists:sports,id'],
            'goal_description' => ['required_without:target_distance_km', 'nullable', 'string', 'min:2', 'max:255'],
            'total_weeks' => ['nullable', 'integer', 'min:2', 'max:24'],
            'start_date' => ['nullable', 'date_format:Y-m-d'],
            'current_distance_km' => ['nullable', 'numeric', 'gt:0', 'max:100'],
            'target_distance_km' => ['nullable', 'numeric', 'gt:0', 'max:100'],
            'current_time_min' => ['nullable', 'numeric', 'gt:0', 'max:600'],
            'target_time_min' => ['nullable', 'numeric', 'gt:0', 'max:600'],
            'goal_id' => ['nullable', 'integer', 'exists:goals,id'],
            'link_goal' => ['nullable', 'boolean'],
        ]);

        $plan = $this->plans->generateForUser($user, $data);
        $plan->loadMissing(['sport', 'goal.sport', 'details']);

        return response()->json(self::formatPlan($plan), 201);
    }

    /** PATCH /sportiq/training-plan-details/{id}/toggle */
    public function toggleDetail(Request $request, string $id): JsonResponse
    {
        $user = $request->user();
        if (! ctype_digit($id)) {
            return response()->json(['detail' => 'Training plan detail not found'], 404);
        }

        $detail = TrainingPlanDetail::query()
            ->whereKey((int) $id)
            ->whereHas('plan', fn ($q) => $q->where('user_id', $user->id))
            ->first();

        if (! $detail) {
            return response()->json(['detail' => 'Training plan detail not found'], 404);
        }

        $result = $this->plans->toggleDetail($detail);

        return response()->json([
            'detail' => self::formatDetail($result['detail']),
            'plan' => self::formatPlan($result['plan']),
            'updated_goals' => $result['updated_goals']->map(fn ($g) => SportIQController::formatGoal($g))->values(),
        ]);
    }

    private static function formatDetail(TrainingPlanDetail $d): array
    {
        return [
            'id' => $d->id,
            'training_plan_id' => $d->training_plan_id,
            'week_number' => $d->week_number,
            'day_of_week' => $d->day_of_week,
            'session_type' => $d->session_type,
            'target_distance_km' => $d->target_distance_km,
            'target_duration_min' => $d->target_duration_min,
            'target_pace' => $d->target_pace,
            'instructions' => $d->instructions,
            'is_completed' => (bool) $d->is_completed,
            'completed_at' => $d->completed_at?->toIso8601String(),
            'workout_id' => $d->workout_id,
        ];
    }

    private static function formatPlan(TrainingPlan $p): array
    {
        $details = $p->relationLoaded('details') ? $p->details : null;
        $activeDetails = $details ? $details->where('session_type', '!=', 'rest') : collect();
        $totalSessions = $activeDetails->count();
        $completedSessions = $activeDetails->where('is_completed', true)->count();
        $progressPct = $totalSessions > 0 ? round(($completedSessions / $totalSessions) * 100, 1) : 0.0;

        return [
            'id' => $p->id,
            'user_id' => $p->user_id,
            'sport_id' => $p->sport_id,
            'goal_id' => $p->goal_id,
            'sport' => $p->relationLoaded('sport') && $p->sport ? [
                'id' => $p->sport->id, 'name' => $p->sport->name, 'slug' => $p->sport->slug,
            ] : null,
            'goal' => $p->relationLoaded('goal') && $p->goal ? SportIQController::formatGoal($p->goal) : null,
            'goal_description' => $p->goal_description,
            'start_date' => $p->start_date?->toDateString(),
            'end_date' => $p->end_date?->toDateString(),
            'total_weeks' => $p->total_weeks,
            'ai_explanation' => $p->ai_explanation,
            'status' => $p->status,
            'completed_sessions' => $completedSessions,
            'total_sessions' => $totalSessions,
            'progress_pct' => $progressPct,
            'details' => $details ? $details->map(fn (TrainingPlanDetail $d) => self::formatDetail($d))->values()->all() : [],
            'created_at' => $p->created_at?->toIso8601String(),
            'updated_at' => $p->updated_at?->toIso8601String(),
        ];
    }
}
