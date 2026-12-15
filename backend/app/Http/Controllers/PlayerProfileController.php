<?php

namespace App\Http\Controllers;

use App\Models\PlayerAvailability;
use App\Models\PlayerProfile;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class PlayerProfileController extends Controller
{
    private function formatProfile(PlayerProfile $p): array
    {
        $p->loadMissing(['sport', 'user:id,username,full_name,avatar_url']);

        return [
            'id' => $p->id,
            'user_id' => $p->user_id,
            'sport_id' => $p->sport_id,
            'position' => $p->position,
            'skill_level' => $p->skill_level,
            'preferred_side' => null,
            'height_cm' => null,
            'weight_kg' => null,
            'city' => $p->city,
            'bio' => $p->bio,
            'is_visible' => (bool) $p->is_visible,
            'created_at' => $p->created_at?->toIso8601String(),
            'updated_at' => $p->updated_at?->toIso8601String(),
            'sport' => $p->sport,
            'user' => $p->user ? [
                'id' => $p->user->id,
                'username' => $p->user->username,
                'full_name' => $p->user->full_name,
                'avatar_url' => $p->user->avatar_url,
            ] : null,
        ];
    }

    private function formatSlot(PlayerAvailability $slot): array
    {
        return [
            'id' => $slot->id,
            'player_profile_id' => $slot->player_profile_id,
            'day_of_week' => (int) $slot->day_of_week,
            'start_time' => substr((string) $slot->start_time, 0, 5),
            'end_time' => substr((string) $slot->end_time, 0, 5),
            'created_at' => $slot->created_at?->toIso8601String(),
        ];
    }

    public function mine(Request $request): JsonResponse
    {
        $user = $request->user();
        $profiles = PlayerProfile::with(['sport', 'user'])
            ->where('user_id', $user->id)
            ->get();

        return response()->json($profiles->map(fn ($p) => $this->formatProfile($p))->values());
    }

    public function myProfile(Request $request): JsonResponse
    {
        $user = $request->user();
        $profile = PlayerProfile::with(['sport', 'user'])->where('user_id', $user->id)->first();
        if (! $profile) {
            return response()->json(['detail' => 'Player profile not found'], 404);
        }

        return response()->json($this->formatProfile($profile));
    }

    public function show(int $userId): JsonResponse
    {
        $profile = PlayerProfile::with(['sport', 'user'])->where('user_id', $userId)->first();
        if (! $profile) {
            return response()->json(['detail' => 'Player profile not found'], 404);
        }

        return response()->json($this->formatProfile($profile));
    }

    public function store(Request $request): JsonResponse
    {
        $user = $request->user();
        $data = $request->validate([
            'sport_id' => 'required|integer|exists:sports,id',
            'skill_level' => 'required|in:beginner,intermediate,advanced,pro',
            'position' => 'nullable|string|max:50',
            'city' => 'nullable|string|max:100',
            'bio' => 'nullable|string|max:500',
            'is_visible' => 'sometimes|boolean',
        ]);

        // Table enforces unique user_id (1 profile per user)
        $existing = PlayerProfile::where('user_id', $user->id)->first();
        if ($existing) {
            $existing->update($data);

            return response()->json($this->formatProfile($existing->fresh(['sport', 'user'])));
        }

        $profile = PlayerProfile::create($data + [
            'user_id' => $user->id,
            'is_visible' => $data['is_visible'] ?? true,
        ]);

        return response()->json($this->formatProfile($profile->fresh(['sport', 'user'])), 201);
    }

    public function update(Request $request, ?int $id = null): JsonResponse
    {
        $user = $request->user();
        $profile = $id
            ? PlayerProfile::where('user_id', $user->id)->find($id)
            : PlayerProfile::where('user_id', $user->id)->first();

        if (! $profile) {
            return response()->json(['detail' => 'Player profile not found'], 404);
        }

        $data = $request->validate([
            'sport_id' => 'sometimes|integer|exists:sports,id',
            'skill_level' => 'sometimes|in:beginner,intermediate,advanced,pro',
            'position' => 'nullable|string|max:50',
            'city' => 'nullable|string|max:100',
            'bio' => 'nullable|string|max:500',
            'is_visible' => 'sometimes|boolean',
        ]);

        $profile->update($data);

        return response()->json($this->formatProfile($profile->fresh(['sport', 'user'])));
    }

    public function destroy(Request $request, int $id): JsonResponse
    {
        $user = $request->user();
        $profile = PlayerProfile::where('user_id', $user->id)->find($id);
        if (! $profile) {
            return response()->json(['detail' => 'Player profile not found'], 404);
        }

        $profile->delete();

        return response()->json(null, 204);
    }

    public function slots(int $id): JsonResponse
    {
        $profile = PlayerProfile::find($id);
        if (! $profile) {
            return response()->json(['detail' => 'Player profile not found'], 404);
        }
        $slots = PlayerAvailability::where('player_profile_id', $profile->id)
            ->orderBy('day_of_week')
            ->orderBy('start_time')
            ->get();

        return response()->json($slots->map(fn ($s) => $this->formatSlot($s))->values());
    }

    public function addSlot(Request $request, int $id): JsonResponse
    {
        $user = $request->user();
        $profile = PlayerProfile::where('user_id', $user->id)->find($id);
        if (! $profile) {
            return response()->json(['detail' => 'Player profile not found'], 404);
        }

        $data = $request->validate([
            'day_of_week' => 'required|integer|between:1,7',
            'start_time' => 'required|date_format:H:i',
            'end_time' => 'required|date_format:H:i|after:start_time',
        ]);

        $slot = PlayerAvailability::create([
            'player_profile_id' => $profile->id,
            'day_of_week' => $data['day_of_week'],
            'start_time' => $data['start_time'].':00',
            'end_time' => $data['end_time'].':00',
        ]);

        return response()->json($this->formatSlot($slot), 201);
    }

    public function updateSlot(Request $request, int $id, int $slotId): JsonResponse
    {
        $user = $request->user();
        $profile = PlayerProfile::where('user_id', $user->id)->find($id);
        if (! $profile) {
            return response()->json(['detail' => 'Player profile not found'], 404);
        }

        $slot = PlayerAvailability::where('player_profile_id', $profile->id)->find($slotId);
        if (! $slot) {
            return response()->json(['detail' => 'Availability slot not found'], 404);
        }

        $data = $request->validate([
            'day_of_week' => 'sometimes|integer|between:1,7',
            'start_time' => 'sometimes|date_format:H:i',
            'end_time' => 'sometimes|date_format:H:i',
        ]);

        if (isset($data['start_time'])) {
            $data['start_time'] .= ':00';
        }
        if (isset($data['end_time'])) {
            $data['end_time'] .= ':00';
        }

        $slot->update($data);

        return response()->json($this->formatSlot($slot));
    }

    public function deleteSlot(Request $request, int $id, int $slotId): JsonResponse
    {
        $user = $request->user();
        $profile = PlayerProfile::where('user_id', $user->id)->find($id);
        if (! $profile) {
            return response()->json(['detail' => 'Player profile not found'], 404);
        }

        $slot = PlayerAvailability::where('player_profile_id', $profile->id)->find($slotId);
        if (! $slot) {
            return response()->json(['detail' => 'Availability slot not found'], 404);
        }

        $slot->delete();

        return response()->json(null, 204);
    }

    // Legacy single-profile availability helpers
    public function availability(Request $request): JsonResponse
    {
        $user = $request->user();
        $profile = PlayerProfile::where('user_id', $user->id)->first();
        if (! $profile) {
            return response()->json([]);
        }

        return $this->slots($profile->id);
    }

    public function addAvailability(Request $request): JsonResponse
    {
        $user = $request->user();
        $profile = PlayerProfile::where('user_id', $user->id)->first();
        if (! $profile) {
            return response()->json(['detail' => 'Player profile not found'], 404);
        }

        return $this->addSlot($request, $profile->id);
    }

    public function removeAvailability(Request $request, int $id): JsonResponse
    {
        $user = $request->user();
        $profile = PlayerProfile::where('user_id', $user->id)->first();
        if (! $profile) {
            return response()->json(['detail' => 'Player profile not found'], 404);
        }

        return $this->deleteSlot($request, $profile->id, $id);
    }
}
