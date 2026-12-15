<?php

namespace App\Http\Controllers;

use App\Models\AthleteProfile;
use App\Models\Notification;
use App\Models\ScoutingReport;
use App\Models\User;
use App\Services\InsufficientDataException;
use App\Services\SportScoutService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;

class ScoutController extends Controller
{
    public const PROFILE_FIELDS = [
        'age', 'gender', 'height_cm', 'weight_kg', 'sprint_100m_sec',
        'run_5km_min', 'vertical_jump_cm', 'agility_sec', 'endurance_level',
    ];

    public function __construct(private readonly SportScoutService $scout) {}

    /** POST /scout/profiles */
    public function storeProfile(Request $request): JsonResponse
    {
        $actor = $request->user()->loadMissing('roles');
        $data = $request->validate(self::profileRules());
        $target = isset($data['user_id']) ? User::find($data['user_id']) : $actor;

        if ($reason = self::denyReason($actor, $target)) {
            return response()->json(['detail' => $reason], 403);
        }

        $profile = AthleteProfile::updateOrCreate(
            ['user_id' => $target->id],
            Arr::only($data, self::PROFILE_FIELDS),
        );

        return response()->json(self::formatProfile($profile->load('user')), $profile->wasRecentlyCreated ? 201 : 200);
    }

    /** GET /scout/profiles/{user_id} */
    public function showProfile(Request $request, int $user_id): JsonResponse
    {
        $actor = $request->user()->loadMissing('roles');
        $target = User::find($user_id);
        if (! $target) {
            return response()->json(['detail' => 'User not found'], 404);
        }
        if ($reason = self::denyReason($actor, $target)) {
            return response()->json(['detail' => $reason], 403);
        }
        $profile = AthleteProfile::with(['user', 'latestReport'])->where('user_id', $user_id)->first();
        if (! $profile) {
            return response()->json(['detail' => 'Athlete profile not found'], 404);
        }

        return response()->json(self::formatProfile($profile) + ['latest_report' => self::formatReportSummary($profile->latestReport)]);
    }

    /** POST /scout/evaluate */
    public function evaluate(Request $request): JsonResponse
    {
        $actor = $request->user()->loadMissing('roles');
        $data = $request->validate(array_merge(self::profileRules(), [
            'athlete_profile_id' => ['sometimes', 'integer', 'exists:athlete_profiles,id'],
            'age' => ['required_without:athlete_profile_id', 'integer', 'min:8', 'max:80'],
            'sport_id' => ['nullable', 'integer', 'exists:sports,id'],
        ]));
        $fields = Arr::only($data, self::PROFILE_FIELDS);

        if (isset($data['athlete_profile_id'])) {
            $profile = AthleteProfile::with('user')->find($data['athlete_profile_id']);
            if ($reason = self::denyReason($actor, $profile->user)) {
                return response()->json(['detail' => $reason], 403);
            }
            if ($fields) {
                $profile->update($fields);
            }
        } else {
            $target = isset($data['user_id']) ? User::find($data['user_id']) : $actor;
            if ($reason = self::denyReason($actor, $target)) {
                return response()->json(['detail' => $reason], 403);
            }
            $profile = AthleteProfile::updateOrCreate(['user_id' => $target->id], $fields);
        }

        try {
            $report = $this->scout->evaluateAndStore($profile, isset($data['sport_id']) ? (int) $data['sport_id'] : null);
        } catch (InsufficientDataException $e) {
            return response()->json(['detail' => $e->getMessage()], 400);
        }

        Notification::create([
            'user_id' => $profile->user_id,
            'type' => 'scouting_report_generated',
            'title' => 'New AI scouting report generated',
            'body' => 'Your AI scouting evaluation is ready with an overall score of '.round((float) $report->overall_score, 1).'/100.',
            'data' => [
                'scouting_report_id' => $report->id,
                'athlete_profile_id' => $profile->id,
                'overall_score' => (float) $report->overall_score,
                'deep_link' => "/scout/report/{$profile->user_id}",
            ],
            'is_read' => false,
        ]);

        return response()->json(self::formatReport($report->load('athleteProfile.user')), 201);
    }

    /** GET /scout/athletes */
    public function athletes(Request $request): JsonResponse
    {
        $actor = $request->user()->loadMissing('roles');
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
        $page = max(1, (int) $request->query('page', 1));
        $size = min(100, max(1, (int) $request->query('page_size', 20)));

        $query = AthleteProfile::query()->with(['user:id,username,full_name,avatar_url', 'latestReport']);

        if (! $actor->hasRole('admin')) {
            $query->whereHas('user', fn ($u) => $u->where('allow_scouting', true));
        }
        if (! empty($f['q'])) {
            $like = '%'.mb_strtolower($f['q']).'%';
            $query->whereHas('user', fn ($u) => $u->where(
                fn ($w) => $w->whereRaw('lower(full_name) like ?', [$like])->orWhereRaw('lower(username) like ?', [$like])
            ));
        }
        if (isset($f['min_age'])) {
            $query->where('age', '>=', $f['min_age']);
        }
        if (isset($f['max_age'])) {
            $query->where('age', '<=', $f['max_age']);
        }
        if (! empty($f['gender'])) {
            $query->where('gender', $f['gender']);
        }

        if (isset($f['min_score']) || isset($f['sport_id'])) {
            $query->whereHas('latestReport', function ($r) use ($f) {
                if (isset($f['min_score'])) {
                    $r->where('scouting_reports.overall_score', '>=', $f['min_score']);
                }
                if (isset($f['sport_id'])) {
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
        $items = $pg->getCollection()->map(fn (AthleteProfile $p) => self::formatProfile($p) + [
            'latest_report' => self::formatReportSummary($p->latestReport),
        ])->all();

        return response()->json([
            'items' => $items,
            'total' => $pg->total(),
            'page' => $pg->currentPage(),
            'page_size' => $pg->perPage(),
        ]);
    }

    /** GET /scout/compare */
    public function compare(Request $request): JsonResponse
    {
        $actor = $request->user()->loadMissing('roles');
        $v = $request->validate([
            'athlete_a' => ['required', 'integer', 'exists:athlete_profiles,id'],
            'athlete_b' => ['required', 'integer', 'different:athlete_a', 'exists:athlete_profiles,id'],
            'sport_id' => ['nullable', 'integer', 'exists:sports,id'],
        ]);

        $a = AthleteProfile::with('user')->find($v['athlete_a']);
        $b = AthleteProfile::with('user')->find($v['athlete_b']);
        foreach ([$a, $b] as $p) {
            if ($reason = self::denyReason($actor, $p->user)) {
                return response()->json(['detail' => $reason], 403);
            }
        }

        try {
            $cmp = $this->scout->compare($a, $b, isset($v['sport_id']) ? (int) $v['sport_id'] : null);
        } catch (InsufficientDataException $e) {
            return response()->json(['detail' => $e->getMessage()], 400);
        }

        $cmp['athletes']['a'] = self::formatProfile($a) + $cmp['athletes']['a'];
        $cmp['athletes']['b'] = self::formatProfile($b) + $cmp['athletes']['b'];

        return response()->json($cmp);
    }

    public static function denyReason(User $actor, User $target): ?string
    {
        $actor->loadMissing('roles');
        if ($actor->id === $target->id || $actor->hasRole('admin')) {
            return null;
        }
        if (! $actor->hasRole('coach')) {
            return 'Insufficient permissions';
        }

        return $target->allow_scouting ? null : 'This athlete has not allowed scouting';
    }

    public static function formatProfile(AthleteProfile $p): array
    {
        return [
            'id' => $p->id,
            'user_id' => $p->user_id,
            'user' => $p->relationLoaded('user') && $p->user ? [
                'id' => $p->user->id, 'username' => $p->user->username,
                'full_name' => $p->user->full_name, 'avatar_url' => $p->user->avatar_url,
            ] : null,
            'age' => $p->age,
            'gender' => $p->gender,
            'height_cm' => $p->height_cm,
            'weight_kg' => $p->weight_kg,
            'sprint_100m_sec' => $p->sprint_100m_sec,
            'run_5km_min' => $p->run_5km_min,
            'vertical_jump_cm' => $p->vertical_jump_cm,
            'agility_sec' => $p->agility_sec,
            'endurance_level' => $p->endurance_level,
            'created_at' => $p->created_at?->toIso8601String(),
            'updated_at' => $p->updated_at?->toIso8601String(),
        ];
    }

    public static function formatReportSummary(?ScoutingReport $r): ?array
    {
        if (! $r) {
            return null;
        }

        return [
            'id' => $r->id,
            'overall_score' => $r->overall_score,
            'benchmark_sport' => $r->percentile_breakdown['benchmark_sport'] ?? null,
            'strengths' => $r->strengths,
            'weaknesses' => $r->weaknesses,
            'recommended_sports' => $r->recommended_sports,
            'created_at' => $r->created_at?->toIso8601String(),
        ];
    }

    private static function formatReport(ScoutingReport $r): array
    {
        return self::formatReportSummary($r) + [
            'athlete_profile_id' => $r->athlete_profile_id,
            'percentile_breakdown' => $r->percentile_breakdown,
            'athlete' => $r->relationLoaded('athleteProfile') ? self::formatProfile($r->athleteProfile) : null,
        ];
    }

    private static function profileRules(): array
    {
        return [
            'user_id' => ['sometimes', 'integer', 'exists:users,id'],
            'age' => ['required', 'integer', 'min:8', 'max:80'],
            'gender' => ['nullable', 'string', 'in:male,female,other'],
            'height_cm' => ['nullable', 'numeric', 'min:100', 'max:250'],
            'weight_kg' => ['nullable', 'numeric', 'min:25', 'max:250'],
            'sprint_100m_sec' => ['nullable', 'numeric', 'min:9', 'max:30'],
            'run_5km_min' => ['nullable', 'numeric', 'min:12', 'max:90'],
            'vertical_jump_cm' => ['nullable', 'numeric', 'min:5', 'max:150'],
            'agility_sec' => ['nullable', 'numeric', 'min:5', 'max:30'],
            'endurance_level' => ['nullable', 'integer', 'min:1', 'max:10'],
        ];
    }
}
