<?php
namespace App\Http\Controllers\SportIQ;

use App\Http\Controllers\Concerns\ResolvesAuthUser;
use App\Http\Controllers\Controller;
use App\Http\Requests\SportIQ\StoreGoalRequest;
use App\Http\Requests\SportIQ\UpdateGoalRequest;
use App\Http\Resources\SportIQ\GoalResource;
use App\Models\Goal;
use App\Services\SportIQ\GoalService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class GoalController extends Controller
{
    use ResolvesAuthUser;

    private const DEFAULT_PAGE_SIZE = 20;

    public function __construct(private GoalService $goals) {}

    /** GET /sportiq/goals[?status=&sport_id=&page=&page_size=] */
    public function index(Request $request): JsonResponse
    {
        $user = $this->authUser();
        $q = $request->validate([
            'status'    => ['nullable', Rule::in(Goal::STATUSES)],
            'sport_id'  => ['nullable', 'integer', 'exists:sports,id'],
            'page'      => ['nullable', 'integer', 'min:1'],
            'page_size' => ['nullable', 'integer', 'between:1,100'],
        ]);
        $page = (int) ($q['page'] ?? 1);
        $pageSize = (int) ($q['page_size'] ?? self::DEFAULT_PAGE_SIZE);

        // Weekly-session counts are rolling and deadlines pass without anyone saving a workout,
        // so re-evaluate every active goal on read; evaluate() also settles overdue ones.
        Goal::query()
            ->where('user_id', $user->id)
            ->where('status', 'active')
            ->get()
            ->each(fn (Goal $goal) => $this->goals->evaluate($goal));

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
            'items'     => GoalResource::collection($paginator->getCollection())->resolve(),
            'total'     => $paginator->total(),
            'page'      => $paginator->currentPage(),
            'page_size' => $paginator->perPage(),
        ]);
    }

    /** POST /sportiq/goals */
    public function store(StoreGoalRequest $request): JsonResponse
    {
        $user = $this->authUser();

        $goal = Goal::create($request->validated() + [
            'user_id'       => $user->id,
            'current_value' => 0,
            'status'        => 'active',
        ]);

        // Pick up workouts already logged today (and, for weekly_sessions, the past 7 days).
        $this->goals->evaluate($goal);
        $goal->load('sport');

        return response()->json((new GoalResource($goal))->resolve(), 201);
    }

    /** PATCH /sportiq/goals/{id}  (title, target_value, deadline of an active goal) */
    public function update(UpdateGoalRequest $request, string $id): JsonResponse
    {
        $user = $this->authUser();

        $goal = $this->findOwned($id, $user->id);
        if (! $goal) {
            return $this->notFound('Goal');
        }
        if ($goal->status !== 'active') {
            return response()->json(['detail' => 'Only active goals can be updated'], 409);
        }

        $goal->fill($request->validated());
        // A new target or deadline can complete the goal straight away or change its status.
        $this->goals->evaluate($goal);
        $goal->load('sport');

        return response()->json((new GoalResource($goal))->resolve());
    }

    /** DELETE /sportiq/goals/{id} */
    public function destroy(string $id): JsonResponse
    {
        $user = $this->authUser();

        $goal = $this->findOwned($id, $user->id);
        if (! $goal) {
            return $this->notFound('Goal');
        }
        $goal->delete();

        return response()->json(['detail' => 'Goal deleted']);
    }

    /**
     * A goal that belongs to someone else is reported as missing, so ids cannot be probed.
     * ctype_digit() also keeps a non-numeric id from reaching PostgreSQL as a bigint comparison.
     */
    private function findOwned(string $id, int $userId): ?Goal
    {
        if (! ctype_digit($id)) {
            return null;
        }

        return Goal::query()->where('user_id', $userId)->whereKey((int) $id)->first();
    }
}
