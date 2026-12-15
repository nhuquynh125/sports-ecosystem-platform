<?php

namespace App\Http\Controllers;

use App\Models\PerformanceMetric;
use App\Models\TeamMember;
use App\Models\TournamentTeam;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;

class UserController extends Controller
{
    public static function formatUser(User $user): array
    {
        $payload = [
            'id' => $user->id,
            'email' => $user->email,
            'username' => $user->username,
            'full_name' => $user->full_name,
            'phone' => $user->phone,
            'avatar_url' => $user->avatar_url,
            'date_of_birth' => $user->date_of_birth?->toDateString(),
            'is_active' => $user->is_active,
            'allow_scouting' => $user->allow_scouting,
            'last_login_at' => $user->last_login_at?->toIso8601String(),
            'created_at' => $user->created_at?->toIso8601String(),
            'updated_at' => $user->updated_at?->toIso8601String(),
        ];

        if ($user->relationLoaded('roles')) {
            $payload['roles'] = $user->roles->pluck('name');
        }

        return $payload;
    }

    /**
     * Build extended profile payload with SportArena teams, tournament history, and performance_metrics summary.
     */
    public static function buildMePayload(User $user): array
    {
        $user->loadMissing('roles');
        $base = self::formatUser($user);

        // Joined SportArena teams
        $memberships = TeamMember::with(['team.sport', 'team.members'])
            ->where('user_id', $user->id)
            ->get();

        $teams = $memberships
            ->filter(fn (TeamMember $m) => $m->team !== null && $m->team->is_active)
            ->map(function (TeamMember $m) {
                $t = $m->team;

                return [
                    'id' => $t->id,
                    'name' => $t->name,
                    'slug' => $t->slug,
                    'role' => $m->role,
                    'city' => $t->city,
                    'logo_url' => $t->logo_url,
                    'member_count' => $t->members->count(),
                    'sport' => $t->sport ? [
                        'id' => $t->sport->id,
                        'name' => $t->sport->name,
                        'slug' => $t->sport->slug,
                    ] : null,
                ];
            })
            ->values()
            ->all();

        // Tournament history via joined teams
        $teamIds = collect($teams)->pluck('id')->all();
        $tournaments = [];
        if (! empty($teamIds)) {
            $registrations = TournamentTeam::with(['tournament.sport', 'team'])
                ->whereIn('team_id', $teamIds)
                ->orderByDesc('created_at')
                ->get();

            $tournaments = $registrations
                ->filter(fn (TournamentTeam $r) => $r->tournament !== null)
                ->map(function (TournamentTeam $r) {
                    $t = $r->tournament;

                    return [
                        'id' => $t->id,
                        'name' => $t->name,
                        'slug' => $t->slug,
                        'status' => $t->status === 'open' ? 'registration' : $t->status,
                        'format' => $t->format,
                        'start_date' => $t->start_date?->toDateString(),
                        'end_date' => $t->end_date?->toDateString(),
                        'team_id' => $r->team_id,
                        'team_name' => $r->team?->name,
                        'registration_status' => $r->status,
                        'sport' => $t->sport ? [
                            'id' => $t->sport->id,
                            'name' => $t->sport->name,
                            'slug' => $t->sport->slug,
                        ] : null,
                    ];
                })
                ->values()
                ->all();
        }

        // Performance metrics summary (overall + by sport)
        $metrics = PerformanceMetric::with('sport')
            ->where('user_id', $user->id)
            ->orderBy('sport_id')
            ->get();

        $overallRow = $metrics->first(fn (PerformanceMetric $m) => $m->sport_id === null);
        $formatMetric = static function (?PerformanceMetric $m): array {
            $played = (int) ($m?->matches_played ?? 0);
            $wins = (int) ($m?->wins ?? 0);

            return [
                'sport_id' => $m?->sport_id,
                'sport_name' => $m?->sport?->name,
                'sport_slug' => $m?->sport?->slug,
                'matches_played' => $played,
                'wins' => $wins,
                'win_rate' => $played > 0 ? round(($wins / $played) * 100, 1) : 0.0,
                'goals_or_points' => (int) ($m?->goals_or_points ?? 0),
                'avg_pace_min_per_km' => $m?->avg_pace_min_per_km,
                'weekly_distance_km' => (float) ($m?->weekly_distance_km ?? 0),
                'elo_rating' => (int) ($m?->elo_rating ?? 1000),
            ];
        };

        $bySport = $metrics
            ->filter(fn (PerformanceMetric $m) => $m->sport_id !== null)
            ->map(fn (PerformanceMetric $m) => $formatMetric($m))
            ->values()
            ->all();

        $base['teams'] = $teams;
        $base['tournaments'] = $tournaments;
        $base['performance_metrics'] = [
            'overall' => $formatMetric($overallRow),
            'by_sport' => $bySport,
        ];

        return $base;
    }

    public function me(Request $request): JsonResponse
    {
        return response()->json(self::buildMePayload($request->user()));
    }

    public function updateMe(Request $request): JsonResponse
    {
        $user = $request->user();

        $validated = $request->validate([
            'full_name' => 'sometimes|string|min:1|max:150',
            'phone' => 'nullable|string|max:30',
            'avatar_url' => 'nullable|string|max:500',
            'date_of_birth' => 'nullable|date_format:Y-m-d|before_or_equal:today',
            'allow_scouting' => 'sometimes|boolean',
        ]);

        $user->update($validated);

        return response()->json(self::buildMePayload($user->fresh('roles')));
    }

    public function changePassword(Request $request): JsonResponse
    {
        $user = $request->user();

        $data = $request->validate([
            'current_password' => 'required|string',
            'new_password' => 'required|string|min:8',
        ]);

        if (! Hash::check($data['current_password'], $user->password_hash)) {
            return response()->json(['detail' => 'Current password does not match.'], 400);
        }

        $user->update(['password_hash' => Hash::make($data['new_password'])]);

        return response()->json(['detail' => 'Password updated successfully.']);
    }

    public function destroyMe(Request $request): JsonResponse
    {
        $user = $request->user();
        $anon = 'deleted_'.$user->id.'_'.substr(md5((string) microtime(true)), 0, 6);

        $user->update([
            'email' => "{$anon}@deleted.local",
            'username' => $anon,
            'full_name' => 'Deleted User',
            'phone' => null,
            'avatar_url' => null,
            'date_of_birth' => null,
            'is_active' => false,
            'allow_scouting' => false,
        ]);

        return response()->json(['detail' => 'Account anonymised and deactivated.']);
    }

    public function index(Request $request): JsonResponse
    {
        $page = max(1, (int) $request->input('page', 1));
        $pageSize = min(100, max(1, (int) $request->input('page_size', 20)));

        $paginator = User::with('roles')->orderByDesc('id')->paginate($pageSize, ['*'], 'page', $page);

        return response()->json([
            'items' => $paginator->getCollection()->map(fn (User $u) => self::formatUser($u))->values(),
            'total' => $paginator->total(),
            'page' => $paginator->currentPage(),
            'page_size' => $paginator->perPage(),
        ]);
    }

    public function show(int $id): JsonResponse
    {
        $user = User::with('roles')->find($id);
        if (! $user) {
            return response()->json(['detail' => 'User not found'], 404);
        }

        return response()->json(self::formatUser($user));
    }
}
