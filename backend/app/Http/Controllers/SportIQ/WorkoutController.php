<?php
namespace App\Http\Controllers\SportIQ;

use App\Http\Controllers\Concerns\ResolvesAuthUser;
use App\Http\Controllers\Controller;
use App\Http\Requests\SportIQ\StoreWorkoutRequest;
use App\Http\Resources\SportIQ\GoalResource;
use App\Http\Resources\SportIQ\PerformanceMetricResource;
use App\Http\Resources\SportIQ\WorkoutResource;
use App\Models\Goal;
use App\Models\Workout;
use App\Services\SportIQ\GoalService;
use App\Services\SportIQ\MetricsService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

class WorkoutController extends Controller
{
    use ResolvesAuthUser;

    private const DEFAULT_PAGE_SIZE = 20;

    public function __construct(private MetricsService $metrics, private GoalService $goals) {}

    /** GET /sportiq/workouts[?sport_id=&workout_type=&from=&to=&page=&page_size=] */
    public function index(Request $request): JsonResponse
    {
        $user = $this->authUser();
        $q = $request->validate([
            'sport_id'     => ['nullable', 'integer', 'exists:sports,id'],
            'workout_type' => ['nullable', Rule::in(Workout::TYPES)],
            'from'         => ['nullable', 'date_format:Y-m-d'],
            'to'           => ['nullable', 'date_format:Y-m-d'],
            'page'         => ['nullable', 'integer', 'min:1'],
            'page_size'    => ['nullable', 'integer', 'between:1,100'],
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
            'items'     => WorkoutResource::collection($paginator->getCollection())->resolve(),
            'total'     => $paginator->total(),
            'page'      => $paginator->currentPage(),
            'page_size' => $paginator->perPage(),
        ]);
    }

    /**
     * POST /sportiq/workouts
     *
     * Besides the new workout, the response carries the refreshed metric rows and the goals whose
     * progress or status changed because of it, so the client can update without extra requests.
     */
    public function store(StoreWorkoutRequest $request): JsonResponse
    {
        $user = $this->authUser();
        $data = $request->validated();

        [$workout, $metrics, $changedGoals] = DB::transaction(function () use ($user, $data) {
            $workout = Workout::create($data + ['user_id' => $user->id]);

            return [
                $workout,
                $this->metrics->refreshForWorkoutChange($user->id, (int) $workout->sport_id),
                $this->goals->syncActive($user->id, (int) $workout->sport_id),
            ];
        });

        $workout->load('sport');
        $changedGoals->each(fn (Goal $goal) => $goal->loadMissing('sport'));

        return response()->json([
            'workout'       => (new WorkoutResource($workout))->resolve(),
            'metrics'       => [
                'sport'   => (new PerformanceMetricResource($metrics['sport']))->resolve(),
                'overall' => (new PerformanceMetricResource($metrics['overall']))->resolve(),
            ],
            'updated_goals' => GoalResource::collection($changedGoals)->resolve(),
        ], 201);
    }

    /** DELETE /sportiq/workouts/{id} */
    public function destroy(string $id): JsonResponse
    {
        $user = $this->authUser();

        // A workout that belongs to someone else is reported as missing, so ids cannot be probed.
        // ctype_digit() also keeps a non-numeric id from reaching PostgreSQL as a bigint comparison.
        $workout = ctype_digit($id)
            ? Workout::query()->where('user_id', $user->id)->whereKey((int) $id)->first()
            : null;
        if (! $workout) {
            return $this->notFound('Workout');
        }

        $sportId = (int) $workout->sport_id;

        [$metrics, $changedGoals] = DB::transaction(function () use ($workout, $user, $sportId) {
            $workout->delete();

            return [
                $this->metrics->refreshForWorkoutChange($user->id, $sportId),
                $this->goals->syncActive($user->id, $sportId),
            ];
        });

        $changedGoals->each(fn (Goal $goal) => $goal->loadMissing('sport'));

        return response()->json([
            'detail'        => 'Workout deleted',
            'metrics'       => [
                'sport'   => (new PerformanceMetricResource($metrics['sport']))->resolve(),
                'overall' => (new PerformanceMetricResource($metrics['overall']))->resolve(),
            ],
            'updated_goals' => GoalResource::collection($changedGoals)->resolve(),
        ]);
    }
}
