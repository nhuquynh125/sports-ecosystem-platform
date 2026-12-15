<?php

namespace App\Http\Controllers;

use App\Models\ChatMessage;
use App\Models\ChatRoom;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class ChatController extends Controller
{
    public function rooms(Request $request): JsonResponse
    {
        $user = $request->user();
        $rooms = ChatRoom::whereHas('members', fn ($q) => $q->where('users.id', $user->id))
            ->with(['members:id,username,full_name,avatar_url'])
            ->orderByDesc('id')
            ->get();

        return response()->json($rooms);
    }

    public function createRoom(Request $request): JsonResponse
    {
        $user = $request->user();

        // Direct 1-on-1 shortcut used by SmartMatch invite: { user_id: int }
        if ($request->filled('user_id') && ! $request->filled('type')) {
            $data = $request->validate([
                'user_id' => 'required|integer|exists:users,id',
            ]);
            $otherId = (int) $data['user_id'];

            $existing = ChatRoom::where('type', 'direct')
                ->whereNull('team_id')
                ->whereNull('tournament_id')
                ->whereHas('members', fn ($q) => $q->where('users.id', $user->id))
                ->whereHas('members', fn ($q) => $q->where('users.id', $otherId))
                ->first();

            if ($existing) {
                return response()->json($existing->load('members:id,username,full_name,avatar_url'));
            }

            $room = DB::transaction(function () use ($user, $otherId) {
                $room = ChatRoom::create([
                    'type' => 'direct',
                    'created_by' => $user->id,
                ]);
                $ids = array_unique([$user->id, $otherId]);
                foreach ($ids as $memberId) {
                    DB::table('chat_room_members')->insertOrIgnore([
                        'room_id' => $room->id,
                        'user_id' => $memberId,
                        'joined_at' => now(),
                    ]);
                }

                return $room;
            });

            return response()->json($room->load('members:id,username,full_name,avatar_url'), 201);
        }

        $validated = $request->validate([
            'type' => 'required|string|in:direct,team,tournament',
            'name' => 'nullable|string|max:150',
            'team_id' => 'nullable|integer|exists:teams,id',
            'tournament_id' => 'nullable|integer|exists:tournaments,id',
            'member_ids' => 'required|array',
            'member_ids.*' => 'integer|exists:users,id',
        ]);

        $room = DB::transaction(function () use ($validated, $user) {
            $room = ChatRoom::create([
                'type' => $validated['type'],
                'name' => $validated['name'] ?? null,
                'team_id' => $validated['team_id'] ?? null,
                'tournament_id' => $validated['tournament_id'] ?? null,
                'created_by' => $user->id,
            ]);

            $memberIds = array_unique(array_merge([$user->id], $validated['member_ids']));
            foreach ($memberIds as $mId) {
                DB::table('chat_room_members')->insertOrIgnore([
                    'room_id' => $room->id,
                    'user_id' => $mId,
                    'joined_at' => now(),
                ]);
            }

            return $room;
        });

        return response()->json($room->load('members:id,username,full_name,avatar_url'), 201);
    }

    public function messages(Request $request, int $roomId): JsonResponse
    {
        $user = $request->user();
        $room = ChatRoom::find($roomId);
        if (! $room) {
            return response()->json(['detail' => 'Chat room not found'], 404);
        }

        $isMember = DB::table('chat_room_members')
            ->where('room_id', $roomId)
            ->where('user_id', $user->id)
            ->exists();

        if (! $isMember && ! $user->hasRole('admin')) {
            return response()->json(['detail' => 'Forbidden'], 403);
        }

        $limit = min(100, max(1, (int) $request->input('page_size', $request->input('limit', 50))));
        $messages = ChatMessage::with('sender:id,username,full_name,avatar_url')
            ->where('room_id', $roomId)
            ->whereNull('deleted_at')
            ->orderBy('id')
            ->take($limit)
            ->get()
            ->map(fn (ChatMessage $m) => [
                'id' => $m->id,
                'room_id' => $m->room_id,
                'sender_id' => $m->sender_id,
                'sender_name' => $m->sender?->full_name ?? 'Player',
                'sender' => $m->sender,
                'content' => $m->content,
                'message_type' => $m->message_type ?? 'text',
                'created_at' => $m->created_at ? (string) $m->created_at : now()->toIso8601String(),
            ]);

        DB::table('chat_room_members')
            ->where('room_id', $roomId)
            ->where('user_id', $user->id)
            ->update(['last_read_at' => now()]);

        return response()->json($messages->values());
    }

    public function sendMessage(Request $request, int $roomId): JsonResponse
    {
        $user = $request->user();
        $room = ChatRoom::find($roomId);
        if (! $room) {
            return response()->json(['detail' => 'Chat room not found'], 404);
        }

        $isMember = DB::table('chat_room_members')
            ->where('room_id', $roomId)
            ->where('user_id', $user->id)
            ->exists();

        if (! $isMember && ! $user->hasRole('admin')) {
            return response()->json(['detail' => 'Forbidden'], 403);
        }

        $validated = $request->validate([
            'content' => 'required|string|max:2000',
            'message_type' => 'nullable|string|in:text,image,system',
        ]);

        $message = ChatMessage::create([
            'room_id' => $roomId,
            'sender_id' => $user->id,
            'content' => $validated['content'],
            'message_type' => $validated['message_type'] ?? 'text',
        ]);

        $message->load('sender:id,username,full_name,avatar_url');

        return response()->json([
            'id' => $message->id,
            'room_id' => $message->room_id,
            'sender_id' => $message->sender_id,
            'sender_name' => $message->sender?->full_name ?? $user->full_name,
            'sender' => $message->sender,
            'content' => $message->content,
            'message_type' => $message->message_type ?? 'text',
            'created_at' => $message->created_at ? (string) $message->created_at : now()->toIso8601String(),
        ], 201);
    }
}
