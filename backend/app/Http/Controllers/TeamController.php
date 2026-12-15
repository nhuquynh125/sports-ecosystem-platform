<?php

namespace App\Http\Controllers;

use App\Models\Team;
use App\Models\TeamMember;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class TeamController extends Controller
{
    public static function formatTeam(Team $team, bool $withMembers = false): array
    {
        $team->loadMissing(['sport', 'captain:id,username,full_name,avatar_url', 'members.user:id,username,full_name,avatar_url']);

        $out = [
            'id' => $team->id,
            'name' => $team->name,
            'slug' => $team->slug,
            'sport' => $team->sport ? [
                'id' => $team->sport->id,
                'name' => $team->sport->name,
                'slug' => $team->sport->slug,
            ] : null,
            'captain' => $team->captain ? [
                'id' => $team->captain->id,
                'username' => $team->captain->username,
                'full_name' => $team->captain->full_name,
                'avatar_url' => $team->captain->avatar_url,
            ] : null,
            'description' => $team->description,
            'logo_url' => $team->logo_url,
            'city' => $team->city,
            'is_active' => (bool) $team->is_active,
            'created_at' => $team->created_at?->toIso8601String(),
            'member_count' => $team->members->count(),
        ];

        if ($withMembers) {
            $out['members'] = $team->members->map(fn (TeamMember $m) => [
                'id' => $m->id,
                'user_id' => $m->user_id,
                'username' => $m->user?->username ?? '',
                'full_name' => $m->user?->full_name ?? '',
                'avatar_url' => $m->user?->avatar_url,
                'role' => $m->role,
                'joined_at' => $m->created_at?->toIso8601String(),
            ])->values()->all();
        }

        return $out;
    }

    public function index(Request $request): JsonResponse
    {
        $query = Team::with(['sport', 'captain', 'members'])
            ->where('is_active', true);

        if ($request->filled('sport_id')) {
            $query->where('sport_id', (int) $request->input('sport_id'));
        }

        $page = max(1, (int) $request->input('page', 1));
        $pageSize = min(100, max(1, (int) $request->input('page_size', 12)));
        $paginator = $query->orderBy('name')->paginate($pageSize, ['*'], 'page', $page);

        return response()->json([
            'items' => $paginator->getCollection()->map(fn (Team $t) => self::formatTeam($t))->values(),
            'total' => $paginator->total(),
            'page' => $paginator->currentPage(),
            'page_size' => $paginator->perPage(),
        ]);
    }

    public function mine(Request $request): JsonResponse
    {
        $user = $request->user();
        $teams = Team::with(['sport', 'captain', 'members'])
            ->where('is_active', true)
            ->whereHas('members', fn ($q) => $q->where('user_id', $user->id))
            ->orderBy('name')
            ->get();

        return response()->json($teams->map(fn (Team $t) => self::formatTeam($t))->values());
    }

    public function show(int $id): JsonResponse
    {
        $team = Team::with(['sport', 'captain', 'members.user'])->where('is_active', true)->find($id);
        if (! $team) {
            return response()->json(['detail' => 'Team not found'], 404);
        }

        return response()->json(self::formatTeam($team, true));
    }

    public function store(Request $request): JsonResponse
    {
        $user = $request->user();
        $data = $request->validate([
            'name' => 'required|string|min:2|max:100',
            'sport_id' => 'required|integer|exists:sports,id',
            'description' => 'nullable|string',
            'logo_url' => 'nullable|string|max:500',
            'city' => 'nullable|string|max:100',
        ]);

        $base = Str::slug($data['name']) ?: 'team';
        $slug = $base;
        $counter = 1;
        while (Team::where('slug', $slug)->exists()) {
            $slug = "{$base}-{$counter}";
            $counter++;
        }

        $team = DB::transaction(function () use ($data, $user, $slug) {
            $team = Team::create([
                'name' => $data['name'],
                'slug' => $slug,
                'sport_id' => $data['sport_id'],
                'captain_id' => $user->id,
                'description' => $data['description'] ?? null,
                'logo_url' => $data['logo_url'] ?? null,
                'city' => $data['city'] ?? null,
                'is_active' => true,
            ]);

            TeamMember::create([
                'team_id' => $team->id,
                'user_id' => $user->id,
                'role' => 'captain',
            ]);

            return $team;
        });

        return response()->json(self::formatTeam($team->load(['sport', 'captain', 'members.user']), true), 201);
    }

    public function update(Request $request, int $id): JsonResponse
    {
        $user = $request->user();
        $team = Team::where('is_active', true)->find($id);
        if (! $team) {
            return response()->json(['detail' => 'Team not found'], 404);
        }
        if ($team->captain_id !== $user->id && ! $user->hasRole('admin')) {
            return response()->json(['detail' => 'Only the team captain can update this team.'], 403);
        }

        $data = $request->validate([
            'name' => 'sometimes|string|min:2|max:100',
            'description' => 'nullable|string',
            'logo_url' => 'nullable|string|max:500',
            'city' => 'nullable|string|max:100',
        ]);

        $team->update($data);

        return response()->json(self::formatTeam($team->fresh(['sport', 'captain', 'members.user']), true));
    }

    public function destroy(Request $request, int $id): JsonResponse
    {
        $user = $request->user();
        $team = Team::find($id);
        if (! $team) {
            return response()->json(['detail' => 'Team not found'], 404);
        }
        if ($team->captain_id !== $user->id && ! $user->hasRole('admin')) {
            return response()->json(['detail' => 'Only the team captain can delete this team.'], 403);
        }

        $team->update(['is_active' => false]);

        return response()->json(null, 204);
    }

    public function addMember(Request $request, int $id): JsonResponse
    {
        $user = $request->user();
        $team = Team::where('is_active', true)->find($id);
        if (! $team) {
            return response()->json(['detail' => 'Team not found'], 404);
        }
        if ($team->captain_id !== $user->id && ! $user->hasRole('admin')) {
            return response()->json(['detail' => 'Only the team captain can add members.'], 403);
        }

        $data = $request->validate([
            'user_id' => 'required|integer|exists:users,id',
        ]);

        $target = User::where('is_active', true)->find($data['user_id']);
        if (! $target) {
            return response()->json(['detail' => 'User not found'], 404);
        }

        $existing = TeamMember::where('team_id', $team->id)->where('user_id', $target->id)->first();
        if ($existing) {
            return response()->json(['detail' => 'User is already a member of this team.'], 409);
        }

        $member = TeamMember::create([
            'team_id' => $team->id,
            'user_id' => $target->id,
            'role' => 'member',
        ]);
        $member->load('user');

        return response()->json([
            'id' => $member->id,
            'user_id' => $member->user_id,
            'username' => $member->user->username,
            'full_name' => $member->user->full_name,
            'avatar_url' => $member->user->avatar_url,
            'role' => $member->role,
            'joined_at' => $member->created_at?->toIso8601String(),
        ], 201);
    }

    public function removeMember(Request $request, int $id, int $userId): JsonResponse
    {
        $user = $request->user();
        $team = Team::where('is_active', true)->find($id);
        if (! $team) {
            return response()->json(['detail' => 'Team not found'], 404);
        }
        if ($team->captain_id !== $user->id && ! $user->hasRole('admin')) {
            return response()->json(['detail' => 'Only the team captain can remove members.'], 403);
        }
        if ($userId === (int) $team->captain_id) {
            return response()->json(['detail' => 'Cannot remove the team captain.'], 400);
        }

        $member = TeamMember::where('team_id', $team->id)->where('user_id', $userId)->first();
        if (! $member) {
            return response()->json(['detail' => 'Team member not found'], 404);
        }

        $member->delete();

        return response()->json(null, 204);
    }
}
