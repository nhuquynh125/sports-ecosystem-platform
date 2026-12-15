<?php

namespace App\Http\Controllers;

use App\Models\Court;
use App\Models\Venue;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class CourtController extends Controller
{
    public function byVenue(int $id): JsonResponse
    {
        $venue = Venue::with('courts.sport')->find($id);
        if (! $venue) {
            return response()->json(['detail' => 'Venue not found'], 404);
        }

        return response()->json(
            $venue->courts->map(fn (Court $c) => VenueController::formatCourt($c))->values()
        );
    }

    public function store(Request $request, int $id): JsonResponse
    {
        $user = $request->user();
        $venue = Venue::find($id);
        if (! $venue) {
            return response()->json(['detail' => 'Venue not found'], 404);
        }
        if ($venue->owner_id !== $user->id && ! $user->hasRole('admin')) {
            return response()->json(['detail' => 'Forbidden: not your venue.'], 403);
        }

        $data = $request->validate([
            'sport_id' => 'required|integer|exists:sports,id',
            'name' => 'required|string|max:100',
            'surface_type' => 'nullable|string|max:20',
            'has_lighting' => 'sometimes|boolean',
            'hourly_price' => 'nullable|numeric|min:0',
            'price_per_slot' => 'nullable|numeric|min:0',
            'slot_duration_minutes' => 'nullable|integer|min:30|max:240',
            'is_active' => 'sometimes|boolean',
        ]);

        $price = $data['hourly_price'] ?? $data['price_per_slot'] ?? 0;

        $court = Court::create([
            'venue_id' => $venue->id,
            'sport_id' => $data['sport_id'],
            'name' => $data['name'],
            'surface_type' => $data['surface_type'] ?? null,
            'has_lighting' => $data['has_lighting'] ?? false,
            'price_per_slot' => $price,
            'slot_duration_minutes' => $data['slot_duration_minutes'] ?? 60,
            'is_active' => $data['is_active'] ?? true,
        ]);

        return response()->json(VenueController::formatCourt($court->load('sport')), 201);
    }

    public function update(Request $request, int $id, int $courtId): JsonResponse
    {
        $user = $request->user();
        $venue = Venue::find($id);
        if (! $venue) {
            return response()->json(['detail' => 'Venue not found'], 404);
        }
        if ($venue->owner_id !== $user->id && ! $user->hasRole('admin')) {
            return response()->json(['detail' => 'Forbidden: not your venue.'], 403);
        }

        $court = Court::where('venue_id', $venue->id)->find($courtId);
        if (! $court) {
            return response()->json(['detail' => 'Court not found'], 404);
        }

        $data = $request->validate([
            'sport_id' => 'sometimes|integer|exists:sports,id',
            'name' => 'sometimes|string|max:100',
            'surface_type' => 'nullable|string|max:20',
            'has_lighting' => 'sometimes|boolean',
            'hourly_price' => 'nullable|numeric|min:0',
            'price_per_slot' => 'nullable|numeric|min:0',
            'slot_duration_minutes' => 'nullable|integer|min:30|max:240',
            'is_active' => 'sometimes|boolean',
        ]);

        $updates = [];
        foreach (['sport_id', 'name', 'surface_type', 'has_lighting', 'slot_duration_minutes', 'is_active'] as $field) {
            if (array_key_exists($field, $data)) {
                $updates[$field] = $data[$field];
            }
        }
        if (array_key_exists('hourly_price', $data) && $data['hourly_price'] !== null) {
            $updates['price_per_slot'] = $data['hourly_price'];
        } elseif (array_key_exists('price_per_slot', $data) && $data['price_per_slot'] !== null) {
            $updates['price_per_slot'] = $data['price_per_slot'];
        }

        $court->update($updates);

        return response()->json(VenueController::formatCourt($court->fresh('sport')));
    }
}
