<?php
namespace App\Http\Controllers\Scout;

use App\Http\Controllers\Controller;
use App\Http\Controllers\Scout\Concerns\ScoutSupport;
use App\Http\Requests\Scout\EvaluateRequest;
use App\Http\Requests\Scout\StoreAthleteProfileRequest;
use App\Models\AthleteProfile;
use App\Models\User;
use App\Services\AI\InsufficientDataException;
use App\Services\AI\SportScoutService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;

class ScoutController extends Controller
{
    use ScoutSupport;

    public function __construct(private readonly SportScoutService $scout) {}

    /** POST /scout/profiles - create or update the athlete profile of a user (default: the caller). */
    public function storeProfile(StoreAthleteProfileRequest $request): JsonResponse
    {
        $actor = $this->actor();
        $data = $request->validated();
        $target = isset($data['user_id']) ? User::find($data['user_id']) : $actor;

        if ($reason = $this->denyReason($actor, $target)) {
            return $this->error($reason, 403);
        }

        $profile = AthleteProfile::updateOrCreate(
            ['user_id' => $target->id],
            Arr::only($data, StoreAthleteProfileRequest::PROFILE_FIELDS),
        );

        return response()->json($this->profilePayload($profile->load('user')), $profile->wasRecentlyCreated ? 201 : 200);
    }

    /** GET /scout/profiles/{user_id} */
    public function showProfile(int $user_id): JsonResponse
    {
        $actor = $this->actor();
        $target = User::find($user_id);
        if (!$target) {
            return $this->error('User not found', 404);
        }
        if ($reason = $this->denyReason($actor, $target)) {
            return $this->error($reason, 403);
        }
        $profile = AthleteProfile::with(['user', 'latestReport'])->where('user_id', $user_id)->first();
        if (!$profile) {
            return $this->error('Athlete profile not found', 404);
        }

        return response()->json($this->profilePayload($profile) + ['latest_report' => $this->reportSummary($profile->latestReport)]);
    }

    /** POST /scout/evaluate - run the engine, store a scouting report, return it. */
    public function evaluate(EvaluateRequest $request): JsonResponse
    {
        $actor = $this->actor();
        $data = $request->validated();
        $fields = Arr::only($data, StoreAthleteProfileRequest::PROFILE_FIELDS);

        if (isset($data['athlete_profile_id'])) {
            $profile = AthleteProfile::with('user')->find($data['athlete_profile_id']);
            if ($reason = $this->denyReason($actor, $profile->user)) {
                return $this->error($reason, 403);
            }
            if ($fields) {
                $profile->update($fields);
            }
        } else {
            $target = isset($data['user_id']) ? User::find($data['user_id']) : $actor;
            if ($reason = $this->denyReason($actor, $target)) {
                return $this->error($reason, 403);
            }
            $profile = AthleteProfile::updateOrCreate(['user_id' => $target->id], $fields);
        }

        try {
            $report = $this->scout->evaluateAndStore($profile, isset($data['sport_id']) ? (int) $data['sport_id'] : null);
        } catch (InsufficientDataException $e) {
            return $this->error($e->getMessage(), 400);
        }

        return response()->json($this->reportPayload($report->load('athleteProfile.user')), 201);
    }

    /** GET /scout/athletes?q=&min_score=&sport_id=&max_age=&min_age=&gender=&sort=score|age|newest&direction=asc|desc */
    public function athletes(Request $request): JsonResponse
    {
        $actor = $this->actor();
        $f = $request->validate([
            'q' => ['nullable', 'string', 'max:100'],
            'min_score' => ['nullable', 'numeric', 'min:0', 'max:100'],
            'sport_id' => ['nullable', 'integer', 'exists:sports,id'],
            'min_age' => ['nullable', 'integer', 'min:0'],
            'max_age' => ['nullable', 'integer', 'min:0'],
            'gender' => ['nullable', 'in:male,female,other'],
            'sort' => ['nullable', 'in:score,age,newest'],
            'direction' => ['nullable', 'in:asc,desc'],
        ]);
        [$page, $size] = $this->paging($request);

        $query = AthleteProfile::query()->with(['user:id,username,full_name,avatar_url', 'latestReport']);

        if (!$this->hasRole($actor, 'admin')) {
            $query->whereHas('user', fn ($u) => $u->where('allow_scouting', true));
        }
        if (!empty($f['q'])) {
            $like = '%' . mb_strtolower($f['q']) . '%';
            $query->whereHas('user', fn ($u) => $u->where(
                fn ($w) => $w->whereRaw('lower(full_name) like ?', [$like])->orWhereRaw('lower(username) like ?', [$like])
            ));
        }
        if (isset($f['min_age'])) { $query->where('age', '>=', $f['min_age']); }
        if (isset($f['max_age'])) { $query->where('age', '<=', $f['max_age']); }
        if (!empty($f['gender'])) { $query->where('gender', $f['gender']); }

        if (isset($f['min_score']) || isset($f['sport_id'])) {
            $query->whereHas('latestReport', function ($r) use ($f) {
                if (isset($f['min_score'])) {
                    $r->where('scouting_reports.overall_score', '>=', $f['min_score']);
                }
                if (isset($f['sport_id'])) {
                    // athletes whose Top-3 KNN recommendation contains the sport
                    $r->whereJsonContains('scouting_reports.recommended_sports', [['sport_id' => (int) $f['sport_id']]]);
                }
            });
        }

        $dir = ($f['direction'] ?? 'desc') === 'asc' ? 'asc' : 'desc';
        match ($f['sort'] ?? 'score') {
            'age' => $query->orderBy('age', $dir),
            'newest' => $query->orderBy('created_at', $dir),
            default => $query->orderByRaw(
                "COALESCE((select sr.overall_score from scouting_reports sr where sr.athlete_profile_id = athlete_profiles.id order by sr.id desc limit 1), -1) {$dir}"
            ),
        };
        $query->orderBy('athlete_profiles.id');

        $pg = $query->paginate($size, ['*'], 'page', $page);
        $items = $pg->getCollection()->map(fn (AthleteProfile $p) => $this->profilePayload($p) + [
            'latest_report' => $this->reportSummary($p->latestReport),
        ])->all();

        return $this->pageResponse($pg, $items);
    }

    /** GET /scout/compare?athlete_a=&athlete_b=[&sport_id=] (ids are athlete_profile ids) */
    public function compare(Request $request): JsonResponse
    {
        $actor = $this->actor();
        $v = $request->validate([
            'athlete_a' => ['required', 'integer', 'exists:athlete_profiles,id'],
            'athlete_b' => ['required', 'integer', 'different:athlete_a', 'exists:athlete_profiles,id'],
            'sport_id' => ['nullable', 'integer', 'exists:sports,id'],
        ]);

        $a = AthleteProfile::with('user')->find($v['athlete_a']);
        $b = AthleteProfile::with('user')->find($v['athlete_b']);
        foreach ([$a, $b] as $p) {
            if ($reason = $this->denyReason($actor, $p->user)) {
                return $this->error($reason, 403);
            }
        }

        try {
            $cmp = $this->scout->compare($a, $b, isset($v['sport_id']) ? (int) $v['sport_id'] : null);
        } catch (InsufficientDataException $e) {
            return $this->error($e->getMessage(), 400);
        }

        $cmp['athletes']['a'] = $this->profilePayload($a) + $cmp['athletes']['a'];
        $cmp['athletes']['b'] = $this->profilePayload($b) + $cmp['athletes']['b'];

        return response()->json($cmp);
    }
}
