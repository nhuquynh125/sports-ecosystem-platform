<?php

namespace App\Http\Controllers;

use App\Models\MatchEvent;
use App\Models\Notification;
use App\Models\Team;
use App\Models\TeamMember;
use App\Models\Tournament;
use App\Models\TournamentGroup;
use App\Models\TournamentMatch;
use App\Models\TournamentTeam;
use App\Services\PerformanceIntegrationService;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class TournamentController extends Controller
{
    public function __construct(private readonly PerformanceIntegrationService $performance) {}

    private function mapStatusOut(string $status): string
    {
        return $status === 'open' ? 'registration' : $status;
    }

    private function formatTournamentOut(Tournament $t, bool $detail = false): array
    {
        $t->loadMissing(['sport', 'organizer:id,username,full_name,avatar_url', 'registrations.team']);

        $out = [
            'id' => $t->id,
            'name' => $t->name,
            'slug' => $t->slug,
            'sport' => $t->sport ? [
                'id' => $t->sport->id,
                'name' => $t->sport->name,
                'slug' => $t->sport->slug,
            ] : null,
            'organizer' => $t->organizer ? [
                'id' => $t->organizer->id,
                'username' => $t->organizer->username,
                'full_name' => $t->organizer->full_name,
                'avatar_url' => $t->organizer->avatar_url,
            ] : null,
            'description' => $t->description,
            'format' => $t->format === 'single_elimination' ? 'knockout' : $t->format,
            'status' => $this->mapStatusOut($t->status),
            'max_teams' => $t->max_teams,
            'prize_pool' => $t->prize_description,
            'location' => $t->city,
            'start_date' => $t->start_date?->toDateString(),
            'end_date' => $t->end_date?->toDateString(),
            'registration_deadline' => $t->registration_deadline?->toDateString(),
            'is_public' => true,
            'registered_team_count' => $t->registrations->where('status', 'approved')->count(),
            'created_at' => $t->created_at?->toIso8601String(),
        ];

        if ($detail) {
            $t->loadMissing(['groups.teams']);
            $regByTeamId = $t->registrations->keyBy('team_id');

            $out['rules'] = null;
            $out['registrations'] = $t->registrations->map(fn (TournamentTeam $r) => [
                'id' => $r->id,
                'team' => $r->team ? [
                    'id' => $r->team->id,
                    'name' => $r->team->name,
                    'slug' => $r->team->slug,
                    'logo_url' => $r->team->logo_url,
                ] : null,
                'registration_status' => $r->status,
                'registered_at' => $r->created_at?->toIso8601String(),
                'reviewed_at' => $r->approved_at?->toIso8601String(),
                'rejection_reason' => null,
            ])->values()->all();

            $out['groups'] = $t->groups->map(fn (TournamentGroup $g) => [
                'id' => $g->id,
                'name' => $g->name,
                'description' => null,
                'created_at' => $g->created_at?->toIso8601String(),
                'teams' => $g->teams->values()->map(function (Team $team, int $idx) use ($regByTeamId) {
                    $tt = $regByTeamId->get($team->id);

                    return [
                        'id' => $team->id,
                        'tournament_team_id' => $tt?->id ?? $team->id,
                        'team' => [
                            'id' => $team->id,
                            'name' => $team->name,
                            'slug' => $team->slug,
                            'logo_url' => $team->logo_url,
                        ],
                        'seeding' => $idx + 1,
                    ];
                })->all(),
            ])->values()->all();
        }

        return $out;
    }

    private function formatMatchOut(TournamentMatch $m): array
    {
        $m->loadMissing(['group', 'homeTeam', 'awayTeam', 'events']);

        return [
            'id' => $m->id,
            'tournament_id' => $m->tournament_id,
            'group_id' => $m->group_id,
            'group_name' => $m->group?->name,
            'home_team_id' => $m->home_team_id,
            'home_team_name' => $m->homeTeam?->name ?? "Team #{$m->home_team_id}",
            'away_team_id' => $m->away_team_id,
            'away_team_name' => $m->awayTeam?->name ?? "Team #{$m->away_team_id}",
            'court_id' => $m->court_id,
            'match_date' => $m->match_date?->toDateString(),
            'time_slot' => $m->time_slot ? substr((string) $m->time_slot, 0, 5) : null,
            'home_score' => $m->home_score,
            'away_score' => $m->away_score,
            'status' => $m->status,
            'events' => $m->events->map(fn (MatchEvent $e) => [
                'id' => $e->id,
                'player_id' => $e->player_id,
                'team_id' => $e->team_id,
                'event_type' => $e->event_type,
                'minute' => $e->minute,
                'notes' => $e->notes,
            ])->values()->all(),
        ];
    }

    public function index(Request $request): JsonResponse
    {
        $query = Tournament::with(['sport', 'organizer', 'registrations']);

        if ($request->filled('sport_id')) {
            $query->where('sport_id', (int) $request->input('sport_id'));
        }
        if ($request->filled('status')) {
            $status = (string) $request->input('status');
            $dbStatus = $status === 'registration' ? 'open' : $status;
            $query->where('status', $dbStatus);
        }

        $page = max(1, (int) $request->input('page', 1));
        $pageSize = min(100, max(1, (int) $request->input('page_size', 12)));
        $paginator = $query->orderByDesc('created_at')->orderByDesc('id')->paginate($pageSize, ['*'], 'page', $page);

        return response()->json([
            'items' => $paginator->getCollection()->map(fn (Tournament $t) => $this->formatTournamentOut($t))->values(),
            'total' => $paginator->total(),
            'page' => $paginator->currentPage(),
            'page_size' => $paginator->perPage(),
        ]);
    }

    public function show(int $id): JsonResponse
    {
        $tournament = Tournament::with(['sport', 'organizer', 'registrations.team', 'groups.teams'])->find($id);
        if (! $tournament) {
            return response()->json(['detail' => 'Tournament not found'], 404);
        }

        return response()->json($this->formatTournamentOut($tournament, true));
    }

    public function store(Request $request): JsonResponse
    {
        $user = $request->user();
        $data = $request->validate([
            'name' => 'required|string|min:2|max:150',
            'sport_id' => 'required|integer|exists:sports,id',
            'description' => 'nullable|string',
            'format' => 'nullable|string|in:round_robin,single_elimination,double_elimination,group_stage,knockout',
            'max_teams' => 'nullable|integer|min:2|max:128',
            'min_teams' => 'nullable|integer|min:2|max:64',
            'prize_pool' => 'nullable|string|max:500',
            'prize_description' => 'nullable|string|max:500',
            'location' => 'nullable|string|max:100',
            'city' => 'nullable|string|max:100',
            'start_date' => 'nullable|date_format:Y-m-d',
            'end_date' => 'nullable|date_format:Y-m-d',
            'registration_deadline' => 'nullable|date_format:Y-m-d',
        ]);

        $format = $data['format'] ?? 'round_robin';
        if ($format === 'knockout') {
            $format = 'single_elimination';
        }

        $base = Str::slug($data['name']) ?: 'tournament';
        $slug = $base;
        $counter = 1;
        while (Tournament::where('slug', $slug)->exists()) {
            $slug = "{$base}-{$counter}";
            $counter++;
        }

        $tournament = Tournament::create([
            'name' => $data['name'],
            'slug' => $slug,
            'sport_id' => $data['sport_id'],
            'organizer_id' => $user->id,
            'format' => $format,
            'status' => 'open',
            'description' => $data['description'] ?? null,
            'city' => $data['location'] ?? $data['city'] ?? null,
            'max_teams' => $data['max_teams'] ?? null,
            'min_teams' => $data['min_teams'] ?? 2,
            'registration_deadline' => $data['registration_deadline'] ?? null,
            'start_date' => $data['start_date'] ?? null,
            'end_date' => $data['end_date'] ?? null,
            'entry_fee' => 0,
            'prize_description' => $data['prize_pool'] ?? $data['prize_description'] ?? null,
        ]);

        return response()->json($this->formatTournamentOut($tournament), 201);
    }

    public function update(Request $request, int $id): JsonResponse
    {
        $user = $request->user();
        $tournament = Tournament::find($id);
        if (! $tournament) {
            return response()->json(['detail' => 'Tournament not found'], 404);
        }
        if ($tournament->organizer_id !== $user->id && ! $user->hasRole('admin')) {
            return response()->json(['detail' => 'Only the tournament organizer can update this tournament.'], 403);
        }

        $data = $request->validate([
            'name' => 'sometimes|string|min:2|max:150',
            'status' => 'sometimes|string|in:draft,open,registration,registration_closed,ongoing,completed,cancelled',
            'description' => 'nullable|string',
            'start_date' => 'nullable|date_format:Y-m-d',
            'end_date' => 'nullable|date_format:Y-m-d',
        ]);

        if (isset($data['status']) && $data['status'] === 'registration') {
            $data['status'] = 'open';
        }

        $tournament->update($data);

        return response()->json($this->formatTournamentOut($tournament->fresh(['sport', 'organizer', 'registrations'])));
    }

    public function destroy(Request $request, int $id): JsonResponse
    {
        $user = $request->user();
        $tournament = Tournament::find($id);
        if (! $tournament) {
            return response()->json(['detail' => 'Tournament not found'], 404);
        }
        if ($tournament->organizer_id !== $user->id && ! $user->hasRole('admin')) {
            return response()->json(['detail' => 'Only the tournament organizer can delete this tournament.'], 403);
        }

        $tournament->delete();

        return response()->json(null, 204);
    }

    public function registerTeam(Request $request, int $id): JsonResponse
    {
        $user = $request->user();
        $tournament = Tournament::find($id);
        if (! $tournament) {
            return response()->json(['detail' => 'Tournament not found'], 404);
        }
        if (! in_array($tournament->status, ['open', 'registration_closed'], true)) {
            return response()->json(['detail' => 'Tournament is not accepting registrations.'], 400);
        }

        $teamId = $request->input('team_id');
        $teamQuery = Team::where('captain_id', $user->id)->where('is_active', true);
        if ($teamId) {
            $teamQuery->where('id', (int) $teamId);
        } else {
            $teamQuery->where('sport_id', $tournament->sport_id);
        }
        $team = $teamQuery->first() ?? Team::where('captain_id', $user->id)->where('is_active', true)->first();

        if (! $team) {
            return response()->json(['detail' => 'You must be a team captain to register a team.'], 400);
        }
        if ((int) $team->sport_id !== (int) $tournament->sport_id) {
            return response()->json(['detail' => 'Team sport does not match tournament sport.'], 400);
        }

        $existing = TournamentTeam::where('tournament_id', $tournament->id)
            ->where('team_id', $team->id)
            ->first();
        if ($existing) {
            return response()->json(['detail' => 'Team is already registered for this tournament.'], 409);
        }

        if ($tournament->max_teams !== null) {
            $approvedCount = TournamentTeam::where('tournament_id', $tournament->id)
                ->where('status', 'approved')
                ->count();
            if ($approvedCount >= $tournament->max_teams) {
                return response()->json(['detail' => 'Tournament is full.'], 400);
            }
        }

        $reg = TournamentTeam::create([
            'tournament_id' => $tournament->id,
            'team_id' => $team->id,
            'status' => 'pending',
        ]);
        $reg->load('team');

        return response()->json([
            'id' => $reg->id,
            'team' => [
                'id' => $team->id,
                'name' => $team->name,
                'slug' => $team->slug,
                'logo_url' => $team->logo_url,
            ],
            'registration_status' => $reg->status,
            'registered_at' => $reg->created_at?->toIso8601String(),
            'reviewed_at' => null,
            'rejection_reason' => null,
        ], 201);
    }

    public function decideRegistration(Request $request, int $id, int $teamId): JsonResponse
    {
        $data = $request->validate([
            'action' => 'required|in:approve,reject',
            'rejection_reason' => 'nullable|string|max:500',
        ]);

        return $this->applyRegistrationDecision($request, $id, $teamId, $data['action'], $data['rejection_reason'] ?? null);
    }

    public function approveTeam(Request $request, int $id, int $teamId): JsonResponse
    {
        return $this->applyRegistrationDecision($request, $id, $teamId, 'approve', null);
    }

    public function rejectTeam(Request $request, int $id, int $teamId): JsonResponse
    {
        return $this->applyRegistrationDecision($request, $id, $teamId, 'reject', $request->input('rejection_reason'));
    }

    private function applyRegistrationDecision(Request $request, int $tournamentId, int $teamId, string $action, ?string $reason): JsonResponse
    {
        $actor = $request->user();
        $tournament = Tournament::find($tournamentId);
        if (! $tournament) {
            return response()->json(['detail' => 'Tournament not found'], 404);
        }
        if ($tournament->organizer_id !== $actor->id && ! $actor->hasRole('admin')) {
            return response()->json(['detail' => 'Only the tournament organizer can review registrations.'], 403);
        }

        $reg = TournamentTeam::with('team')
            ->where('tournament_id', $tournamentId)
            ->where('team_id', $teamId)
            ->first();

        if (! $reg) {
            return response()->json(['detail' => 'Registration not found'], 404);
        }
        if ($reg->status !== 'pending') {
            return response()->json(['detail' => 'Registration has already been decided.'], 400);
        }

        $newStatus = $action === 'approve' ? 'approved' : 'rejected';
        $reg->update([
            'status' => $newStatus,
            'approved_by' => $actor->id,
            'approved_at' => now(),
        ]);

        // Notify team captain and members
        $team = $reg->team;
        $recipientIds = TeamMember::where('team_id', $teamId)->pluck('user_id')->all();
        if ($team && ! in_array($team->captain_id, $recipientIds, true)) {
            $recipientIds[] = $team->captain_id;
        }

        $teamName = $team?->name ?? "Team #{$teamId}";
        $notifType = $newStatus === 'approved' ? 'tournament_registration_approved' : 'tournament_registration_rejected';
        $notifTitle = $newStatus === 'approved'
            ? 'Tournament registration approved'
            : 'Tournament registration rejected';
        $notifBody = $newStatus === 'approved'
            ? "Team {$teamName} has been approved for {$tournament->name}."
            : ("Team {$teamName} registration for {$tournament->name} was rejected.".($reason ? " Reason: {$reason}" : ''));

        foreach (array_unique($recipientIds) as $uid) {
            Notification::create([
                'user_id' => $uid,
                'type' => $notifType,
                'title' => $notifTitle,
                'body' => $notifBody,
                'data' => [
                    'tournament_id' => $tournament->id,
                    'team_id' => $teamId,
                    'status' => $newStatus,
                    'reason' => $reason,
                    'deep_link' => "/tournaments/{$tournament->id}",
                ],
                'is_read' => false,
            ]);
        }

        return response()->json([
            'id' => $reg->id,
            'team' => $team ? [
                'id' => $team->id,
                'name' => $team->name,
                'slug' => $team->slug,
                'logo_url' => $team->logo_url,
            ] : null,
            'registration_status' => $reg->status,
            'registered_at' => $reg->created_at?->toIso8601String(),
            'reviewed_at' => $reg->approved_at?->toIso8601String(),
            'rejection_reason' => $reason,
        ]);
    }

    public function assignGroups(Request $request, int $id): JsonResponse
    {
        $actor = $request->user();
        $tournament = Tournament::find($id);
        if (! $tournament) {
            return response()->json(['detail' => 'Tournament not found'], 404);
        }
        if ($tournament->organizer_id !== $actor->id && ! $actor->hasRole('admin')) {
            return response()->json(['detail' => 'Only the tournament organizer can create groups.'], 403);
        }

        $data = $request->validate([
            'name' => 'required|string|max:50',
            'team_ids' => 'required|array|min:1',
            'team_ids.*' => 'integer',
        ]);

        if (TournamentGroup::where('tournament_id', $tournament->id)->where('name', $data['name'])->exists()) {
            return response()->json(['detail' => "Group '{$data['name']}' already exists in this tournament."], 409);
        }

        $approvedTeamIds = TournamentTeam::where('tournament_id', $tournament->id)
            ->where('status', 'approved')
            ->pluck('team_id')
            ->all();

        foreach ($data['team_ids'] as $teamId) {
            if (! in_array((int) $teamId, $approvedTeamIds, true)) {
                return response()->json(['detail' => "Team {$teamId} is not approved for this tournament."], 400);
            }
        }

        $group = DB::transaction(function () use ($tournament, $data) {
            $group = TournamentGroup::create([
                'tournament_id' => $tournament->id,
                'name' => $data['name'],
            ]);

            foreach (array_unique($data['team_ids']) as $teamId) {
                DB::table('group_teams')->insertOrIgnore([
                    'group_id' => $group->id,
                    'team_id' => (int) $teamId,
                ]);
            }

            return $group;
        });

        $group->load('teams');

        return response()->json([
            'id' => $group->id,
            'name' => $group->name,
            'description' => null,
            'created_at' => $group->created_at?->toIso8601String(),
            'teams' => $group->teams->values()->map(fn (Team $t, int $idx) => [
                'id' => $t->id,
                'tournament_team_id' => $t->id,
                'team' => [
                    'id' => $t->id,
                    'name' => $t->name,
                    'slug' => $t->slug,
                    'logo_url' => $t->logo_url,
                ],
                'seeding' => $idx + 1,
            ])->all(),
        ], 201);
    }

    public function generateSchedule(Request $request, int $id): JsonResponse
    {
        $actor = $request->user();
        $tournament = Tournament::with('groups.teams')->find($id);
        if (! $tournament) {
            return response()->json(['detail' => 'Tournament not found'], 404);
        }
        if ($tournament->organizer_id !== $actor->id && ! $actor->hasRole('admin')) {
            return response()->json(['detail' => 'Only the tournament organizer can generate the schedule.'], 403);
        }

        $data = $request->validate([
            'court_ids' => 'required|array|min:1',
            'court_ids.*' => 'integer|exists:courts,id',
            'start_date' => 'required|date_format:Y-m-d',
            'end_date' => 'required|date_format:Y-m-d|after_or_equal:start_date',
            'daily_time_slots' => 'required|array|min:1',
            'daily_time_slots.*' => 'string|regex:/^\d{2}:\d{2}(:\d{2})?$/',
            'min_matches_per_team' => 'nullable|integer|min:1|max:20',
        ]);

        // Clear non-completed matches to make regeneration idempotent
        TournamentMatch::where('tournament_id', $tournament->id)
            ->whereIn('status', ['scheduled', 'ongoing', 'postponed', 'cancelled'])
            ->delete();

        // Build fixture list from groups, or fallback to all approved teams if no groups
        $fixtures = [];
        if ($tournament->groups->isNotEmpty()) {
            foreach ($tournament->groups as $group) {
                $teamIds = $group->teams->pluck('id')->all();
                foreach ($this->circleMethodRounds($teamIds) as $round) {
                    foreach ($round as [$home, $away]) {
                        $fixtures[] = ['group_id' => $group->id, 'home' => $home, 'away' => $away];
                    }
                }
            }
        } else {
            $approved = TournamentTeam::where('tournament_id', $tournament->id)
                ->where('status', 'approved')
                ->pluck('team_id')
                ->all();
            foreach ($this->circleMethodRounds($approved) as $round) {
                foreach ($round as [$home, $away]) {
                    $fixtures[] = ['group_id' => null, 'home' => $home, 'away' => $away];
                }
            }
        }

        // Build available (date, time_slot, court_id) slots
        $slots = [];
        $cursor = Carbon::parse($data['start_date']);
        $end = Carbon::parse($data['end_date']);
        while ($cursor->lte($end)) {
            $d = $cursor->toDateString();
            foreach ($data['daily_time_slots'] as $ts) {
                $slotTime = substr($ts, 0, 5).':00';
                foreach ($data['court_ids'] as $courtId) {
                    $slots[] = [$d, $slotTime, (int) $courtId];
                }
            }
            $cursor->addDay();
        }

        $usedCourtSlots = TournamentMatch::whereIn('court_id', $data['court_ids'])
            ->whereBetween('match_date', [$data['start_date'], $data['end_date']])
            ->get()
            ->mapWithKeys(fn (TournamentMatch $m) => [
                "{$m->court_id}|{$m->match_date?->toDateString()}|".substr((string) $m->time_slot, 0, 5) => true,
            ])
            ->all();

        $busyTeamAtSlot = [];
        $created = 0;
        $conflictsSkipped = 0;

        foreach ($fixtures as $fix) {
            $placed = false;
            foreach ($slots as [$d, $slotTime, $courtId]) {
                $hhmm = substr($slotTime, 0, 5);
                $courtKey = "{$courtId}|{$d}|{$hhmm}";
                $homeKey = "{$fix['home']}|{$d}|{$hhmm}";
                $awayKey = "{$fix['away']}|{$d}|{$hhmm}";

                if (isset($usedCourtSlots[$courtKey]) || isset($busyTeamAtSlot[$homeKey]) || isset($busyTeamAtSlot[$awayKey])) {
                    continue;
                }

                TournamentMatch::create([
                    'tournament_id' => $tournament->id,
                    'group_id' => $fix['group_id'],
                    'home_team_id' => $fix['home'],
                    'away_team_id' => $fix['away'],
                    'court_id' => $courtId,
                    'match_date' => $d,
                    'time_slot' => $slotTime,
                    'status' => 'scheduled',
                ]);

                $usedCourtSlots[$courtKey] = true;
                $busyTeamAtSlot[$homeKey] = true;
                $busyTeamAtSlot[$awayKey] = true;
                $created++;
                $placed = true;
                break;
            }
            if (! $placed) {
                $conflictsSkipped++;
            }
        }

        if ($created > 0 && $tournament->status === 'open') {
            $tournament->update(['status' => 'ongoing']);
        }

        return response()->json([
            'matches_created' => $created,
            'conflicts_skipped' => $conflictsSkipped,
        ]);
    }

    /** @return list<list<array{0:int,1:int}>> */
    private function circleMethodRounds(array $teamIds): array
    {
        $teams = array_values($teamIds);
        if (count($teams) < 2) {
            return [];
        }
        if (count($teams) % 2 === 1) {
            $teams[] = 0;
        }
        $n = count($teams);
        $rounds = [];
        for ($r = 0; $r < $n - 1; $r++) {
            $round = [];
            for ($i = 0; $i < intdiv($n, 2); $i++) {
                $h = $teams[$i];
                $a = $teams[$n - 1 - $i];
                if ($h !== 0 && $a !== 0) {
                    $round[] = [$h, $a];
                }
            }
            $rounds[] = $round;
            $first = $teams[0];
            $last = array_pop($teams);
            array_shift($teams);
            array_unshift($teams, $first, $last);
        }

        return $rounds;
    }

    public function matches(int $id): JsonResponse
    {
        $tournament = Tournament::find($id);
        if (! $tournament) {
            return response()->json(['detail' => 'Tournament not found'], 404);
        }

        $matches = TournamentMatch::with(['group', 'homeTeam', 'awayTeam', 'events'])
            ->where('tournament_id', $id)
            ->orderBy('match_date')
            ->orderBy('time_slot')
            ->orderBy('id')
            ->get();

        return response()->json($matches->map(fn (TournamentMatch $m) => $this->formatMatchOut($m))->values());
    }

    public function updateMatchResult(Request $request, int $id, int $matchId): JsonResponse
    {
        $actor = $request->user();
        $tournament = Tournament::find($id);
        if (! $tournament) {
            return response()->json(['detail' => 'Tournament not found'], 404);
        }
        if ($tournament->organizer_id !== $actor->id && ! $actor->hasRole('admin')) {
            return response()->json(['detail' => 'Only the tournament organizer can submit match results.'], 403);
        }

        $match = TournamentMatch::with('events')
            ->where('tournament_id', $id)
            ->find($matchId);

        if (! $match) {
            return response()->json(['detail' => 'Tournament match not found'], 404);
        }
        if ($match->status === 'cancelled') {
            return response()->json(['detail' => 'Cannot submit result for a cancelled match.'], 400);
        }

        $data = $request->validate([
            'home_score' => 'required|integer|min:0',
            'away_score' => 'required|integer|min:0',
            'events' => 'nullable|array',
            'events.*.player_id' => 'nullable|integer|exists:users,id',
            'events.*.team_id' => 'required|integer|exists:teams,id',
            'events.*.event_type' => 'required|string|in:goal,assist,yellow_card,red_card,own_goal',
            'events.*.minute' => 'nullable|integer|min:1|max:120',
            'events.*.notes' => 'nullable|string|max:255',
        ]);

        $wasAlreadyCompleted = $match->status === 'completed';

        $previousGoals = [];
        foreach ($match->events as $ev) {
            if ($ev->event_type === 'goal' && $ev->player_id) {
                $previousGoals[$ev->player_id] = ($previousGoals[$ev->player_id] ?? 0) + 1;
            }
        }

        $newGoals = [];
        foreach ($data['events'] ?? [] as $ev) {
            if ($ev['event_type'] === 'goal' && ! empty($ev['player_id'])) {
                $pid = (int) $ev['player_id'];
                $newGoals[$pid] = ($newGoals[$pid] ?? 0) + 1;
            }
        }

        DB::transaction(function () use ($match, $data) {
            $match->update([
                'home_score' => $data['home_score'],
                'away_score' => $data['away_score'],
                'status' => 'completed',
            ]);

            MatchEvent::where('match_id', $match->id)->delete();

            foreach ($data['events'] ?? [] as $ev) {
                MatchEvent::create([
                    'match_id' => $match->id,
                    'player_id' => $ev['player_id'] ?? null,
                    'team_id' => $ev['team_id'],
                    'event_type' => $ev['event_type'],
                    'minute' => $ev['minute'] ?? null,
                    'notes' => $ev['notes'] ?? null,
                ]);
            }
        });

        $this->performance->recordTournamentMatchResult(
            $match->fresh(),
            (int) $tournament->sport_id,
            $wasAlreadyCompleted,
            $previousGoals,
            $newGoals
        );

        return response()->json($this->formatMatchOut($match->fresh(['group', 'homeTeam', 'awayTeam', 'events'])));
    }

    public function standings(int $id): JsonResponse
    {
        $tournament = Tournament::with('groups.teams')->find($id);
        if (! $tournament) {
            return response()->json(['detail' => 'Tournament not found'], 404);
        }

        $rows = [];
        $completedMatches = TournamentMatch::where('tournament_id', $id)
            ->where('status', 'completed')
            ->get();

        foreach ($tournament->groups as $group) {
            $stats = [];
            foreach ($group->teams as $team) {
                $stats[$team->id] = [
                    'team_id' => $team->id,
                    'team_name' => $team->name,
                    'group_id' => $group->id,
                    'group_name' => $group->name,
                    'played' => 0,
                    'won' => 0,
                    'drawn' => 0,
                    'lost' => 0,
                    'goals_for' => 0,
                    'goals_against' => 0,
                    'goal_difference' => 0,
                    'points' => 0,
                ];
            }

            foreach ($completedMatches->where('group_id', $group->id) as $m) {
                if (! isset($stats[$m->home_team_id], $stats[$m->away_team_id])) {
                    continue;
                }
                $hs = (int) $m->home_score;
                $as = (int) $m->away_score;

                $stats[$m->home_team_id]['played']++;
                $stats[$m->away_team_id]['played']++;
                $stats[$m->home_team_id]['goals_for'] += $hs;
                $stats[$m->home_team_id]['goals_against'] += $as;
                $stats[$m->away_team_id]['goals_for'] += $as;
                $stats[$m->away_team_id]['goals_against'] += $hs;

                if ($hs > $as) {
                    $stats[$m->home_team_id]['won']++;
                    $stats[$m->home_team_id]['points'] += 3;
                    $stats[$m->away_team_id]['lost']++;
                } elseif ($as > $hs) {
                    $stats[$m->away_team_id]['won']++;
                    $stats[$m->away_team_id]['points'] += 3;
                    $stats[$m->home_team_id]['lost']++;
                } else {
                    $stats[$m->home_team_id]['drawn']++;
                    $stats[$m->away_team_id]['drawn']++;
                    $stats[$m->home_team_id]['points'] += 1;
                    $stats[$m->away_team_id]['points'] += 1;
                }
            }

            $groupRows = array_values($stats);
            foreach ($groupRows as &$r) {
                $r['goal_difference'] = $r['goals_for'] - $r['goals_against'];
            }
            usort($groupRows, fn ($a, $b) => ($b['points'] <=> $a['points'])
                ?: ($b['goal_difference'] <=> $a['goal_difference'])
                ?: ($b['goals_for'] <=> $a['goals_for'])
            );

            $rows = array_merge($rows, $groupRows);
        }

        return response()->json($rows);
    }

    public function topScorers(int $id): JsonResponse
    {
        $tournament = Tournament::find($id);
        if (! $tournament) {
            return response()->json(['detail' => 'Tournament not found'], 404);
        }

        $matchIds = TournamentMatch::where('tournament_id', $id)->pluck('id');
        $events = MatchEvent::with(['player:id,full_name,username', 'team:id,name'])
            ->whereIn('match_id', $matchIds)
            ->where('event_type', 'goal')
            ->whereNotNull('player_id')
            ->get();

        $tallies = [];
        foreach ($events as $ev) {
            $key = $ev->player_id.'|'.$ev->team_id;
            if (! isset($tallies[$key])) {
                $tallies[$key] = [
                    'player_id' => $ev->player_id,
                    'player_name' => $ev->player?->full_name ?? "Player #{$ev->player_id}",
                    'team_id' => $ev->team_id,
                    'team_name' => $ev->team?->name ?? "Team #{$ev->team_id}",
                    'goals' => 0,
                ];
            }
            $tallies[$key]['goals']++;
        }

        $list = array_values($tallies);
        usort($list, fn ($a, $b) => $b['goals'] <=> $a['goals']);

        return response()->json($list);
    }
}
