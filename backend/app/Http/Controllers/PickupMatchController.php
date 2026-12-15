<?php

namespace App\Http\Controllers;

use App\Models\Booking;
use App\Models\ChatRoom;
use App\Models\MatchPlayer;
use App\Models\Notification;
use App\Models\PickupMatch;
use App\Models\PickupRating;
use App\Services\PerformanceIntegrationService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class PickupMatchController extends Controller
{
    public function __construct(private readonly PerformanceIntegrationService $performance) {}

    private function formatMatch(PickupMatch $m): array
    {
        $m->loadMissing([
            'host:id,username,full_name,avatar_url',
            'sport:id,name,slug',
            'players.user:id,username,full_name,avatar_url',
            'booking.court.venue',
        ]);

        $joinedPlayers = $m->players->where('status', 'joined')->values();
        $booking = $m->booking;

        return [
            'id' => $m->id,
            'title' => $m->title,
            'host_id' => $m->host_id,
            'host' => $m->host ? [
                'id' => $m->host->id,
                'username' => $m->host->username,
                'full_name' => $m->host->full_name,
                'avatar_url' => $m->host->avatar_url,
            ] : null,
            'sport_id' => $m->sport_id,
            'sport' => $m->sport ? [
                'id' => $m->sport->id,
                'name' => $m->sport->name,
                'slug' => $m->sport->slug,
            ] : null,
            'area' => $m->area,
            'location_detail' => $m->location_detail,
            'skill_level' => $m->skill_level,
            'match_date' => $m->match_date?->toDateString(),
            'time_slot' => substr((string) $m->time_slot, 0, 5),
            'duration_minutes' => (int) $m->duration_minutes,
            'max_players' => (int) $m->max_players,
            'current_player_count' => $joinedPlayers->count(),
            'current_players' => $joinedPlayers->count(),
            'status' => $m->status,
            'description' => $m->description,
            'chat_room_id' => $m->chat_room_id,
            'booking_id' => $m->booking_id,
            'booking' => $booking ? [
                'id' => $booking->id,
                'booking_code' => 'BK-'.str_pad((string) $booking->id, 6, '0', STR_PAD_LEFT),
                'booking_date' => $booking->booking_date?->toDateString(),
                'time_slot' => substr((string) $booking->time_slot, 0, 5),
                'status' => $booking->status,
                'court_id' => $booking->court_id,
                'court_name' => $booking->court?->name,
                'venue_id' => $booking->court?->venue_id,
                'venue_name' => $booking->court?->venue?->name,
                'venue_address' => $booking->court?->venue?->address,
                'venue_city' => $booking->court?->venue?->city,
            ] : null,
            'players' => $joinedPlayers->map(fn (MatchPlayer $p) => [
                'user_id' => $p->user_id,
                'status' => $p->status,
                'attended' => (bool) $p->attended,
                'user' => $p->user ? [
                    'id' => $p->user->id,
                    'username' => $p->user->username,
                    'full_name' => $p->user->full_name,
                    'avatar_url' => $p->user->avatar_url,
                ] : null,
            ])->all(),
        ];
    }

    public function index(Request $request): JsonResponse
    {
        $query = PickupMatch::with([
            'host:id,username,full_name,avatar_url',
            'sport:id,name,slug',
            'players.user:id,username,full_name,avatar_url',
            'booking.court.venue',
        ]);

        if ($request->filled('sport_id')) {
            $query->where('sport_id', (int) $request->input('sport_id'));
        }
        if ($request->filled('area')) {
            $area = '%'.mb_strtolower((string) $request->input('area')).'%';
            $query->whereRaw('LOWER(area) LIKE ?', [$area]);
        }
        if ($request->filled('skill_level')) {
            $query->where('skill_level', $request->input('skill_level'));
        }
        if ($request->filled('match_date')) {
            $query->whereDate('match_date', $request->input('match_date'));
        }

        if ($request->has('status')) {
            $status = (string) $request->input('status');
            if ($status !== '') {
                $query->where('status', $status);
            }
        } else {
            $query->whereIn('status', ['open', 'full', 'ongoing']);
        }

        $limit = min(200, max(1, (int) $request->input('limit', 60)));
        $matches = $query->orderBy('match_date')->orderBy('time_slot')->take($limit)->get();

        return response()->json($matches->map(fn (PickupMatch $m) => $this->formatMatch($m))->values());
    }

    public function store(Request $request): JsonResponse
    {
        $user = $request->user();
        $data = $request->validate([
            'sport_id' => 'required|integer|exists:sports,id',
            'title' => 'required|string|min:2|max:150',
            'area' => 'required|string|max:100',
            'location_detail' => 'nullable|string|max:255',
            'skill_level' => 'required|in:beginner,intermediate,advanced,pro',
            'match_date' => 'required|date_format:Y-m-d',
            'time_slot' => 'required|string|regex:/^\d{2}:\d{2}(:\d{2})?$/',
            'duration_minutes' => 'nullable|integer|min:30|max:360',
            'max_players' => 'required|integer|min:2|max:100',
            'description' => 'nullable|string|max:1000',
            'booking_id' => 'nullable|integer|exists:bookings,id',
        ]);

        $booking = null;
        if (! empty($data['booking_id'])) {
            $booking = Booking::with('court.venue')->find($data['booking_id']);
            if (! $booking || ($booking->user_id !== $user->id && ! $user->hasRole('admin'))) {
                return response()->json(['detail' => 'You can only link your own confirmed booking.'], 403);
            }
            if ($booking->status === 'cancelled') {
                return response()->json(['detail' => 'Cannot link a cancelled booking.'], 400);
            }
        }

        $match = DB::transaction(function () use ($data, $user, $booking) {
            $room = ChatRoom::create([
                'type' => 'direct',
                'name' => $data['title'],
                'created_by' => $user->id,
            ]);
            DB::table('chat_room_members')->insertOrIgnore([
                'room_id' => $room->id,
                'user_id' => $user->id,
                'joined_at' => now(),
            ]);

            $locationDetail = $data['location_detail'] ?? ($booking?->court?->venue ? "{$booking->court->venue->name} - {$booking->court->name}" : null);

            $match = PickupMatch::create([
                'host_id' => $user->id,
                'sport_id' => $data['sport_id'],
                'title' => $data['title'],
                'area' => $data['area'],
                'location_detail' => $locationDetail,
                'skill_level' => $data['skill_level'],
                'match_date' => $data['match_date'],
                'time_slot' => substr($data['time_slot'], 0, 5).':00',
                'duration_minutes' => $data['duration_minutes'] ?? 90,
                'max_players' => $data['max_players'],
                'description' => $data['description'] ?? null,
                'status' => 'open',
                'chat_room_id' => $room->id,
                'booking_id' => $booking?->id,
            ]);

            MatchPlayer::create([
                'match_id' => $match->id,
                'user_id' => $user->id,
                'status' => 'joined',
                'attended' => false,
            ]);

            return $match;
        });

        return response()->json($this->formatMatch($match), 201);
    }

    public function show(int $id): JsonResponse
    {
        $match = PickupMatch::with([
            'host:id,username,full_name,avatar_url',
            'sport:id,name,slug',
            'players.user:id,username,full_name,avatar_url',
            'booking.court.venue',
        ])->find($id);

        if (! $match) {
            return response()->json(['detail' => 'Match not found'], 404);
        }

        return response()->json($this->formatMatch($match));
    }

    public function update(Request $request, int $id): JsonResponse
    {
        $user = $request->user();
        $match = PickupMatch::find($id);
        if (! $match) {
            return response()->json(['detail' => 'Match not found'], 404);
        }
        if ($match->host_id !== $user->id && ! $user->hasRole('admin')) {
            return response()->json(['detail' => 'Only the match host can update this match.'], 403);
        }

        $data = $request->validate([
            'title' => 'sometimes|string|min:2|max:150',
            'area' => 'sometimes|string|max:100',
            'skill_level' => 'sometimes|in:beginner,intermediate,advanced,pro',
            'match_date' => 'sometimes|date_format:Y-m-d',
            'time_slot' => 'sometimes|string|regex:/^\d{2}:\d{2}(:\d{2})?$/',
            'max_players' => 'sometimes|integer|min:2|max:100',
            'description' => 'nullable|string|max:1000',
            'status' => 'sometimes|in:open,full,ongoing,completed,cancelled',
            'booking_id' => 'nullable|integer|exists:bookings,id',
        ]);

        if (isset($data['time_slot'])) {
            $data['time_slot'] = substr($data['time_slot'], 0, 5).':00';
        }
        if (! empty($data['booking_id'])) {
            $booking = Booking::find($data['booking_id']);
            if (! $booking || ($booking->user_id !== $user->id && ! $user->hasRole('admin')) || $booking->status === 'cancelled') {
                return response()->json(['detail' => 'Invalid booking selected.'], 400);
            }
        }

        $wasCompleted = $match->status === 'completed';
        $match->update($data);

        if (! $wasCompleted && $match->status === 'completed') {
            $this->performance->recordPickupMatchCompleted($match);
        }

        return response()->json($this->formatMatch($match->fresh()));
    }

    public function destroy(Request $request, int $id): JsonResponse
    {
        $user = $request->user();
        $match = PickupMatch::find($id);
        if (! $match) {
            return response()->json(['detail' => 'Match not found'], 404);
        }
        if ($match->host_id !== $user->id && ! $user->hasRole('admin')) {
            return response()->json(['detail' => 'Only the match host can cancel this match.'], 403);
        }

        $match->update(['status' => 'cancelled']);

        return response()->json(null, 204);
    }

    public function join(Request $request, int $id): JsonResponse
    {
        $user = $request->user();
        $match = PickupMatch::with('sport')->find($id);
        if (! $match) {
            return response()->json(['detail' => 'Match not found'], 404);
        }
        if (! in_array($match->status, ['open', 'full'], true)) {
            return response()->json(['detail' => "Cannot join a match with status '{$match->status}'."], 400);
        }

        $existingJoined = MatchPlayer::where('match_id', $match->id)
            ->where('user_id', $user->id)
            ->where('status', 'joined')
            ->exists();
        if ($existingJoined) {
            return response()->json(['detail' => 'You have already joined this match.'], 409);
        }

        $currentCount = MatchPlayer::where('match_id', $match->id)->where('status', 'joined')->count();
        if ($currentCount >= $match->max_players) {
            return response()->json(['detail' => 'Match is full.'], 400);
        }

        $playerRow = DB::transaction(function () use ($match, $user, $currentCount) {
            $row = MatchPlayer::where('match_id', $match->id)->where('user_id', $user->id)->first();
            if ($row) {
                $row->update(['status' => 'joined']);
            } else {
                $row = MatchPlayer::create([
                    'match_id' => $match->id,
                    'user_id' => $user->id,
                    'status' => 'joined',
                    'attended' => false,
                ]);
            }

            if ($match->chat_room_id) {
                DB::table('chat_room_members')->insertOrIgnore([
                    'room_id' => $match->chat_room_id,
                    'user_id' => $user->id,
                    'joined_at' => now(),
                ]);
            }

            if ($currentCount + 1 >= $match->max_players && $match->status === 'open') {
                $match->update(['status' => 'full']);
            }

            if ($match->host_id !== $user->id) {
                $sportName = $match->sport?->name ?? 'Sport';
                $dateStr = $match->match_date?->format('d/m/Y') ?? '';
                Notification::create([
                    'user_id' => $match->host_id,
                    'type' => 'match_joined',
                    'title' => 'New player joined your match',
                    'body' => "{$user->full_name} joined your {$sportName} match \"{$match->title}\" on {$dateStr} ({$match->area}).",
                    'data' => [
                        'match_id' => $match->id,
                        'user_id' => $user->id,
                        'deep_link' => "/matches/{$match->id}",
                    ],
                    'is_read' => false,
                ]);
            }

            return $row;
        });

        return response()->json($playerRow->load('user:id,username,full_name,avatar_url'), 201);
    }

    public function leave(Request $request, int $id): JsonResponse
    {
        $user = $request->user();
        $match = PickupMatch::find($id);
        if (! $match) {
            return response()->json(['detail' => 'Match not found'], 404);
        }
        if (in_array($match->status, ['completed', 'cancelled'], true)) {
            return response()->json(['detail' => 'Cannot leave a completed or cancelled match.'], 400);
        }
        if ($match->host_id === $user->id) {
            return response()->json(['detail' => 'The host cannot leave their own match.'], 400);
        }

        $row = MatchPlayer::where('match_id', $match->id)
            ->where('user_id', $user->id)
            ->where('status', 'joined')
            ->first();

        if (! $row) {
            return response()->json(['detail' => 'Match participant not found'], 404);
        }

        $row->update(['status' => 'left']);
        if ($match->status === 'full') {
            $match->update(['status' => 'open']);
        }

        return response()->json(null, 204);
    }

    public function rate(Request $request, int $id): JsonResponse
    {
        $rater = $request->user();
        $match = PickupMatch::find($id);
        if (! $match) {
            return response()->json(['detail' => 'Match not found'], 404);
        }
        if ($match->status !== 'completed') {
            return response()->json(['detail' => 'Ratings can only be submitted after the match is completed.'], 400);
        }

        $data = $request->validate([
            'rated_user_id' => 'required|integer|exists:users,id',
            'skill_score' => 'required|integer|between:1,5',
            'punctuality_score' => 'required|integer|between:1,5',
            'comment' => 'nullable|string|max:500',
        ]);

        if ((int) $data['rated_user_id'] === $rater->id) {
            return response()->json(['detail' => 'You cannot rate yourself.'], 400);
        }

        $raterRow = MatchPlayer::where('match_id', $match->id)
            ->where('user_id', $rater->id)
            ->where('status', 'joined')
            ->first();
        if (! $raterRow) {
            return response()->json(['detail' => 'Only match participants can submit ratings.'], 403);
        }

        $ratedRow = MatchPlayer::where('match_id', $match->id)
            ->where('user_id', $data['rated_user_id'])
            ->where('status', 'joined')
            ->first();
        if (! $ratedRow) {
            return response()->json(['detail' => 'The rated user did not participate in this match.'], 400);
        }

        $duplicate = PickupRating::where('match_id', $match->id)
            ->where('rater_id', $rater->id)
            ->where('rated_user_id', $data['rated_user_id'])
            ->exists();
        if ($duplicate) {
            return response()->json(['detail' => 'You have already rated this player for this match.'], 409);
        }

        $alreadyHadHighRating = PickupRating::where('match_id', $match->id)
            ->where('rated_user_id', $data['rated_user_id'])
            ->where('skill_score', '>=', 4)
            ->exists();

        $rating = PickupRating::create([
            'match_id' => $match->id,
            'rater_id' => $rater->id,
            'rated_user_id' => $data['rated_user_id'],
            'skill_score' => $data['skill_score'],
            'punctuality_score' => $data['punctuality_score'],
            'comment' => $data['comment'] ?? null,
        ]);

        $this->performance->recordPickupMatchRating(
            $match,
            $ratedRow,
            (int) $data['skill_score'],
            ! $alreadyHadHighRating
        );

        return response()->json($rating, 201);
    }
}
