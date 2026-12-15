<?php

namespace App\Http\Controllers\SportIQ;

use App\Http\Controllers\Concerns\ResolvesAuthUser;
use App\Http\Controllers\Controller;
use App\Http\Requests\SportIQ\GenerateTrainingPlanRequest;
use App\Http\Resources\SportIQ\GoalResource;
use App\Http\Resources\SportIQ\TrainingPlanDetailResource;
use App\Http\Resources\SportIQ\TrainingPlanResource;
use App\Models\TrainingPlan;
use App\Models\TrainingPlanDetail;
use App\Services\AI\TrainingPlanService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class TrainingPlanController extends Controller
{
    use ResolvesAuthUser;

    private const DEFAULT_PAGE_SIZE = 10;

    public function __construct(private readonly TrainingPlanService $plans) {}

    /** GET /sportiq/training-plans */
    public function index(Request $request): JsonResponse
    {
        $user = $this->authUser();
        $q = $request->validate([
            'status'    => ['nullable', 'in:active,completed,paused,archived'],
            'sport_id'  => ['nullable', 'integer', 'exists:sports,id'],
            'page'      => ['nullable', 'integer', 'min:1'],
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
            'items'     => TrainingPlanResource::collection($paginator->getCollection())->resolve(),
            'total'     => $paginator->total(),
            'page'      => $paginator->currentPage(),
            'page_size' => $paginator->perPage(),
        ]);
    }

    /** POST /sportiq/training-plans/generate */
    public function generate(GenerateTrainingPlanRequest $request): JsonResponse
    {
        $user = $this->authUser();
        $plan = $this->plans->generateForUser($user, $request->validated());
        $plan->loadMissing(['sport', 'goal.sport', 'details']);

        return response()->json((new TrainingPlanResource($plan))->resolve(), 201);
    }

    /** PATCH /sportiq/training-plan-details/{id}/toggle */
    public function toggleDetail(string $id): JsonResponse
    {
        $user = $this->authUser();
        if (! ctype_digit($id)) {
            return $this->notFound('Training plan detail');
        }

        $detail = TrainingPlanDetail::query()
            ->whereKey((int) $id)
            ->whereHas('plan', fn ($q) => $q->where('user_id', $user->id))
            ->first();

        if (! $detail) {
            return $this->notFound('Training plan detail');
        }

        $result = $this->plans->toggleDetail($detail);

        return response()->json([
            'detail'        => (new TrainingPlanDetailResource($result['detail']))->resolve(),
            'plan'          => (new TrainingPlanResource($result['plan']))->resolve(),
            'updated_goals' => GoalResource::collection($result['updated_goals'])->resolve(),
        ]);
    }
}
