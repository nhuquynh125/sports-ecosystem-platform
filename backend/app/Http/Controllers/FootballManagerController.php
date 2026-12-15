<?php

namespace App\Http\Controllers;

use App\Models\Club;
use App\Models\ClubPlayer;
use App\Models\Lineup;
use App\Services\FootballManagerAIService;
use App\Support\Formations;
use App\Support\RatingGenerator;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

class FootballManagerController extends Controller
{
    public function __construct(
        private readonly FootballManagerAIService $ai,
    ) {}

    private const TEAMS_TABLE = 'teams';

    private const TEAM_NAME_COLUMN = 'name';

    private const MEMBERS_TABLE = 'team_members';

    private const MEMBERS_TEAM_FK = 'team_id';

    private const MEMBERS_USER_FK = 'user_id';

    /** Position cycle used when importing, so a squad always covers every formation. */
    private const IMPORT_POSITIONS = [
        'GK', 'CB', 'CB', 'LB', 'RB', 'CM', 'CDM', 'CM', 'LW', 'RW', 'ST',
        'CAM', 'CB', 'ST', 'GK', 'CM', 'LW', 'RW',
    ];

    public function clubs(Request $request): JsonResponse
    {
        $clubs = Club::query()
            ->withCount('players')
            ->withAvg('players as avg_overall', 'overall_rating')
            ->orderBy('name')
            ->get()
            ->map(fn (Club $c) => $this->clubPayload($c, $request));

        return response()->json(['data' => $clubs]);
    }

    public function storeClub(Request $request): JsonResponse
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:80'],
            'short_name' => ['required', 'string', 'min:2', 'max:5'],
            'formation' => ['sometimes', Rule::in(Formations::names())],
            'tactical_style' => ['sometimes', Rule::in(['balanced', 'possession', 'counter', 'pressing', 'defensive'])],
        ]);

        $club = Club::create($data + ['owner_id' => $request->user()->id]);

        return response()->json(['data' => $this->clubPayload($club->fresh(), $request)], 201);
    }

    public function showClub(Request $request, Club $club): JsonResponse
    {
        $club->load('players');
        $active = $club->lineups()->where('is_active', true)->first();

        return response()->json([
            'data' => $this->clubPayload($club, $request) + [
                'players' => $club->players,
                'active_lineup' => $active,
            ],
        ]);
    }

    public function storePlayer(Request $request, Club $club): JsonResponse
    {
        $this->authorizeOwner($request, $club);

        $data = $request->validate($this->playerRules());
        if ($this->jerseyTaken($club->id, $data['jersey_number'])) {
            $this->fail('Jersey number already used in this club.', 422);
        }

        $player = $club->players()->create($data);

        return response()->json(['data' => $player->fresh()], 201);
    }

    public function updatePlayer(Request $request, ClubPlayer $player): JsonResponse
    {
        $this->authorizeOwner($request, $player->club);

        $data = $request->validate($this->playerRules(partial: true));
        if (isset($data['jersey_number']) && $this->jerseyTaken($player->club_id, $data['jersey_number'], $player->id)) {
            $this->fail('Jersey number already used in this club.', 422);
        }

        $player->update($data);

        return response()->json(['data' => $player->fresh()]);
    }

    public function destroyPlayer(Request $request, ClubPlayer $player): JsonResponse
    {
        $this->authorizeOwner($request, $player->club);

        DB::transaction(function () use ($player) {
            Lineup::where('club_id', $player->club_id)->get()->each(function (Lineup $l) use ($player) {
                $slots = $l->slots ?? [];
                $changed = false;
                foreach ($slots as $i => $pid) {
                    if ((int) $pid === $player->id) {
                        $slots[$i] = null;
                        $changed = true;
                    }
                }
                if ($changed) {
                    $l->update(['slots' => $slots]);
                }
            });
            $player->delete();
        });

        return response()->json(['data' => ['deleted' => true]]);
    }

    public function importableTeams(): JsonResponse
    {
        $teams = DB::table(self::TEAMS_TABLE)
            ->select('id', self::TEAM_NAME_COLUMN.' as name')
            ->selectSub(
                DB::table(self::MEMBERS_TABLE)
                    ->whereColumn(self::MEMBERS_TEAM_FK, self::TEAMS_TABLE.'.id')
                    ->selectRaw('count(*)'),
                'members_count'
            )
            ->orderBy(self::TEAM_NAME_COLUMN)
            ->get();

        return response()->json(['data' => $teams]);
    }

    public function importTeam(Request $request, Club $club, int $teamId): JsonResponse
    {
        $this->authorizeOwner($request, $club);

        $team = DB::table(self::TEAMS_TABLE)->where('id', $teamId)->first();
        if (! $team) {
            $this->fail('Team not found.', 404);
        }

        $members = DB::table(self::MEMBERS_TABLE)
            ->join('users', 'users.id', '=', self::MEMBERS_TABLE.'.'.self::MEMBERS_USER_FK)
            ->where(self::MEMBERS_TABLE.'.'.self::MEMBERS_TEAM_FK, $teamId)
            ->orderBy('users.id')
            ->get(['users.id as user_id', 'users.full_name as name']);

        $existing = $club->players()->pluck('user_id')->filter()->all();
        $usedNumbers = $club->players()->pluck('jersey_number')->all();
        $imported = [];
        $skipped = 0;

        DB::transaction(function () use ($members, $club, $existing, &$usedNumbers, &$imported, &$skipped) {
            foreach ($members as $i => $m) {
                if (in_array($m->user_id, $existing, true)) {
                    $skipped++;

                    continue;
                }

                $number = $this->nextFreeNumber($usedNumbers);
                if ($number === null) {
                    $skipped++;

                    continue;
                }
                $usedNumbers[] = $number;

                $position = self::IMPORT_POSITIONS[$i % count(self::IMPORT_POSITIONS)];
                $imported[] = $club->players()->create([
                    'user_id' => $m->user_id,
                    'name' => $m->name,
                    'jersey_number' => $number,
                    'position' => $position,
                ] + RatingGenerator::forPosition($position, (int) $m->user_id));
            }
        });

        return response()->json([
            'data' => [
                'imported' => count($imported),
                'skipped' => $skipped,
                'players' => collect($imported)->map->fresh()->values(),
            ],
        ], 201);
    }

    public function lineups(Club $club): JsonResponse
    {
        return response()->json(['data' => $club->lineups()->get()]);
    }

    public function storeLineup(Request $request, Club $club): JsonResponse
    {
        $this->authorizeOwner($request, $club);

        $data = $request->validate([
            'name' => ['required', 'string', 'max:80'],
            'formation' => ['required', Rule::in(Formations::names())],
            'slots' => ['required', 'array'],
            'is_active' => ['sometimes', 'boolean'],
        ]);

        $slots = $this->normaliseSlots($data['slots'], $club);

        $lineup = DB::transaction(function () use ($club, $data, $slots) {
            $active = (bool) ($data['is_active'] ?? true);
            if ($active) {
                $club->lineups()->update(['is_active' => false]);
                $club->update(['formation' => $data['formation']]);
            }

            return $club->lineups()->create([
                'name' => $data['name'],
                'formation' => $data['formation'],
                'slots' => $slots,
                'is_active' => $active,
            ]);
        });

        return response()->json(['data' => $lineup], 201);
    }

    public function analyze(Request $request, Club $club): JsonResponse
    {
        $data = $request->validate([
            'opponent_formation' => ['nullable', 'string', Rule::in(['4-3-3', '4-4-2', '3-5-2', '4-2-3-1'])],
            'formation' => ['nullable', 'string', Rule::in(Formations::names())],
            'slots' => ['nullable', 'array'],
        ]);

        $slots = isset($data['slots']) ? $this->normaliseSlots($data['slots'], $club) : null;

        return response()->json([
            'data' => $this->ai->analyze(
                $club,
                $data['opponent_formation'] ?? null,
                $data['formation'] ?? null,
                $slots,
            ),
        ]);
    }

    public function ask(Request $request, Club $club): JsonResponse
    {
        $data = $request->validate([
            'question' => ['required', 'string', 'min:2', 'max:500'],
            'opponent_formation' => ['nullable', 'string', Rule::in(['4-3-3', '4-4-2', '3-5-2', '4-2-3-1'])],
            'formation' => ['nullable', 'string', Rule::in(Formations::names())],
            'slots' => ['nullable', 'array'],
        ]);

        $slots = isset($data['slots']) ? $this->normaliseSlots($data['slots'], $club) : null;

        return response()->json([
            'data' => $this->ai->answerQuestion(
                $club,
                $data['question'],
                $data['opponent_formation'] ?? null,
                $data['formation'] ?? null,
                $slots,
            ),
        ]);
    }

    public function simulate(Request $request): JsonResponse
    {
        $data = $request->validate([
            'home_club_id' => ['required', 'integer', 'exists:clubs,id'],
            'away_club_id' => ['required', 'integer', 'exists:clubs,id', 'different:home_club_id'],
            'iterations' => ['sometimes', 'integer', 'between:100,5000'],
        ]);

        $homeClub = Club::findOrFail((int) $data['home_club_id']);
        $awayClub = Club::findOrFail((int) $data['away_club_id']);

        return response()->json([
            'data' => $this->ai->simulateMatch(
                $homeClub,
                $awayClub,
                (int) ($data['iterations'] ?? FootballManagerAIService::MONTE_CARLO_RUNS),
            ),
        ]);
    }

    private function playerRules(bool $partial = false): array
    {
        $req = $partial ? 'sometimes' : 'required';
        $stat = [$req, 'integer', 'between:1,99'];

        return [
            'name' => [$req, 'string', 'max:80'],
            'jersey_number' => [$req, 'integer', 'between:1,99'],
            'position' => [$req, Rule::in(Formations::POSITIONS)],
            'pace' => $stat,
            'shooting' => $stat,
            'passing' => $stat,
            'defending' => $stat,
            'physical' => $stat,
        ];
    }

    /**
     * @return array<string, int|null>
     */
    private function normaliseSlots(array $input, Club $club): array
    {
        $valid = $club->players()->pluck('id')->flip();
        $out = [];
        $seen = [];

        for ($i = 0; $i <= 10; $i++) {
            $id = $input[(string) $i] ?? $input[$i] ?? null;
            if ($id !== null) {
                $id = (int) $id;
                if (! $valid->has($id)) {
                    $this->fail("Slot {$i}: player does not belong to this club.", 422);
                }
                if (isset($seen[$id])) {
                    $this->fail('A player can only occupy one slot.', 422);
                }
                $seen[$id] = true;
            }
            $out[(string) $i] = $id;
        }

        foreach (array_keys($input) as $k) {
            if (! is_numeric($k) || (int) $k < 0 || (int) $k > 10) {
                $this->fail('Slot indexes must be between 0 and 10.', 422);
            }
        }

        return $out;
    }

    private function clubPayload(Club $club, Request $request): array
    {
        return [
            'id' => $club->id,
            'owner_id' => $club->owner_id,
            'name' => $club->name,
            'short_name' => $club->short_name,
            'formation' => $club->formation,
            'tactical_style' => $club->tactical_style,
            'players_count' => $club->players_count ?? $club->players()->count(),
            'avg_overall' => isset($club->avg_overall) ? (int) round($club->avg_overall) : null,
            'is_owner' => $club->owner_id === $request->user()?->id,
            'created_at' => $club->created_at,
            'updated_at' => $club->updated_at,
        ];
    }

    private function jerseyTaken(int $clubId, int $number, ?int $ignoreId = null): bool
    {
        return ClubPlayer::where('club_id', $clubId)
            ->where('jersey_number', $number)
            ->when($ignoreId, fn ($q) => $q->where('id', '!=', $ignoreId))
            ->exists();
    }

    private function nextFreeNumber(array $used): ?int
    {
        for ($n = 1; $n <= 99; $n++) {
            if (! in_array($n, $used, true)) {
                return $n;
            }
        }

        return null;
    }

    private function authorizeOwner(Request $request, Club $club): void
    {
        if ($club->owner_id !== $request->user()?->id) {
            $this->fail('Only the club owner can do this.', 403);
        }
    }

    private function fail(string $detail, int $status): never
    {
        throw new HttpResponseException(response()->json(['detail' => $detail], $status));
    }
}
