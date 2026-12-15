<?php

namespace App\Http\Controllers;

use App\Models\Booking;
use App\Models\Court;
use App\Models\Venue;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class VenueController extends Controller
{
    public static function formatCourt(Court $court): array
    {
        $court->loadMissing('sport');

        return [
            'id' => $court->id,
            'venue_id' => $court->venue_id,
            'sport_id' => $court->sport_id,
            'sport' => $court->sport,
            'name' => $court->name,
            'surface_type' => $court->surface_type,
            'capacity' => null,
            'hourly_price' => (float) ($court->price_per_slot ?? 0),
            'slot_duration_minutes' => (int) ($court->slot_duration_minutes ?? 60),
            'is_active' => (bool) $court->is_active,
            'created_at' => $court->created_at?->toIso8601String(),
            'updated_at' => $court->updated_at?->toIso8601String(),
        ];
    }

    private function formatVenueList(Venue $venue): array
    {
        $activeCourts = $venue->courts->where('is_active', true);
        $sports = $activeCourts->pluck('sport')->filter()->unique('id')->values();
        $prices = $activeCourts->pluck('price_per_slot')->filter(fn ($p) => $p !== null);

        return [
            'id' => $venue->id,
            'owner_id' => $venue->owner_id,
            'name' => $venue->name,
            'description' => $venue->description,
            'address' => $venue->address,
            'city' => $venue->city,
            'district' => $venue->district,
            'latitude' => $venue->latitude,
            'longitude' => $venue->longitude,
            'phone' => $venue->phone,
            'open_time' => substr((string) $venue->open_time, 0, 8),
            'close_time' => substr((string) $venue->close_time, 0, 8),
            'is_active' => (bool) $venue->is_active,
            'created_at' => $venue->created_at?->toIso8601String(),
            'updated_at' => $venue->updated_at?->toIso8601String(),
            'court_count' => $activeCourts->count(),
            'min_hourly_price' => $prices->isNotEmpty() ? (float) $prices->min() : null,
            'sports' => $sports,
        ];
    }

    private function formatVenueDetail(Venue $venue): array
    {
        $courts = $venue->courts->sortBy('id')->values();
        $sports = $courts->where('is_active', true)->pluck('sport')->filter()->unique('id')->values();

        return [
            'id' => $venue->id,
            'owner_id' => $venue->owner_id,
            'name' => $venue->name,
            'description' => $venue->description,
            'address' => $venue->address,
            'city' => $venue->city,
            'district' => $venue->district,
            'latitude' => $venue->latitude,
            'longitude' => $venue->longitude,
            'phone' => $venue->phone,
            'open_time' => substr((string) $venue->open_time, 0, 8),
            'close_time' => substr((string) $venue->close_time, 0, 8),
            'is_active' => (bool) $venue->is_active,
            'created_at' => $venue->created_at?->toIso8601String(),
            'updated_at' => $venue->updated_at?->toIso8601String(),
            'sports' => $sports,
            'courts' => $courts->map(fn ($c) => self::formatCourt($c))->values(),
        ];
    }

    public function index(Request $request): JsonResponse
    {
        $query = Venue::with(['courts.sport'])->where('is_active', true);

        if ($request->filled('sport_id')) {
            $sportId = (int) $request->input('sport_id');
            $query->whereHas('courts', fn ($q) => $q->where('sport_id', $sportId)->where('is_active', true));
        }
        if ($request->filled('city')) {
            $city = '%'.mb_strtolower((string) $request->input('city')).'%';
            $query->whereRaw('LOWER(city) LIKE ?', [$city]);
        }
        if ($request->filled('q')) {
            $term = '%'.mb_strtolower((string) $request->input('q')).'%';
            $query->where(function ($sub) use ($term) {
                $sub->whereRaw('LOWER(name) LIKE ?', [$term])
                    ->orWhereRaw('LOWER(address) LIKE ?', [$term])
                    ->orWhereRaw('LOWER(city) LIKE ?', [$term]);
            });
        }

        $page = max(1, (int) $request->input('page', 1));
        $pageSize = min(100, max(1, (int) $request->input('page_size', 12)));
        $paginator = $query->orderBy('name')->paginate($pageSize, ['*'], 'page', $page);

        return response()->json([
            'items' => $paginator->getCollection()->map(fn ($v) => $this->formatVenueList($v))->values(),
            'total' => $paginator->total(),
            'page' => $paginator->currentPage(),
            'page_size' => $paginator->perPage(),
        ]);
    }

    public function mine(Request $request): JsonResponse
    {
        $user = $request->user();
        $page = max(1, (int) $request->input('page', 1));
        $pageSize = min(100, max(1, (int) $request->input('page_size', 20)));

        $query = Venue::with(['courts.sport'])
            ->when(! $user->hasRole('admin'), fn ($q) => $q->where('owner_id', $user->id))
            ->orderBy('name');

        $paginator = $query->paginate($pageSize, ['*'], 'page', $page);

        return response()->json([
            'items' => $paginator->getCollection()->map(fn ($v) => $this->formatVenueDetail($v))->values(),
            'total' => $paginator->total(),
            'page' => $paginator->currentPage(),
            'page_size' => $paginator->perPage(),
        ]);
    }

    public function show(int $id): JsonResponse
    {
        $venue = Venue::with(['courts.sport'])->find($id);
        if (! $venue) {
            return response()->json(['detail' => 'Venue not found'], 404);
        }

        return response()->json($this->formatVenueDetail($venue));
    }

    public function availability(Request $request, int $id): JsonResponse
    {
        $venue = Venue::with(['courts.sport'])->find($id);
        if (! $venue) {
            return response()->json(['detail' => 'Venue not found'], 404);
        }

        $data = $request->validate([
            'date' => 'required|date_format:Y-m-d',
        ]);
        $date = $data['date'];
        $now = Carbon::now();

        $courts = $venue->courts->where('is_active', true)->values();
        $courtIds = $courts->pluck('id')->all();

        $bookedByCourt = Booking::whereIn('court_id', $courtIds)
            ->whereDate('booking_date', $date)
            ->whereIn('status', ['confirmed', 'completed'])
            ->get()
            ->groupBy('court_id');

        $open = Carbon::parse($date.' '.substr((string) $venue->open_time, 0, 5));
        $close = Carbon::parse($date.' '.substr((string) $venue->close_time, 0, 5));

        $courtAvailabilities = $courts->map(function (Court $court) use ($open, $close, $now, $bookedByCourt) {
            $slotMinutes = max(30, (int) ($court->slot_duration_minutes ?? 60));
            $bookedSlots = ($bookedByCourt->get($court->id) ?? collect())
                ->map(fn (Booking $b) => substr((string) $b->time_slot, 0, 5))
                ->all();

            $slots = [];
            $cursor = $open->copy();
            while ($cursor->copy()->addMinutes($slotMinutes)->lte($close)) {
                $startStr = $cursor->format('H:i:s');
                $endStr = $cursor->copy()->addMinutes($slotMinutes)->format('H:i:s');
                $hhmm = $cursor->format('H:i');

                if (in_array($hhmm, $bookedSlots, true)) {
                    $status = 'booked';
                } elseif ($cursor->lt($now)) {
                    $status = 'past';
                } else {
                    $status = 'available';
                }

                $slots[] = [
                    'start_time' => $startStr,
                    'end_time' => $endStr,
                    'status' => $status,
                    'price' => (float) ($court->price_per_slot ?? 0),
                ];
                $cursor->addMinutes($slotMinutes);
            }

            return [
                'court' => self::formatCourt($court),
                'slots' => $slots,
            ];
        })->values();

        return response()->json([
            'venue_id' => $venue->id,
            'date' => $date,
            'slot_minutes' => 60,
            'open_time' => substr((string) $venue->open_time, 0, 8),
            'close_time' => substr((string) $venue->close_time, 0, 8),
            'courts' => $courtAvailabilities,
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        $user = $request->user();
        $data = $request->validate([
            'name' => 'required|string|max:150',
            'description' => 'nullable|string',
            'address' => 'required|string|max:255',
            'city' => 'required|string|max:100',
            'district' => 'nullable|string|max:100',
            'phone' => 'nullable|string|max:30',
            'open_time' => 'required|string',
            'close_time' => 'required|string',
            'is_active' => 'sometimes|boolean',
        ]);

        $data['open_time'] = substr($data['open_time'], 0, 5).':00';
        $data['close_time'] = substr($data['close_time'], 0, 5).':00';

        $venue = Venue::create($data + ['owner_id' => $user->id]);
        $venue->load('courts.sport');

        return response()->json($this->formatVenueDetail($venue), 201);
    }

    public function update(Request $request, int $id): JsonResponse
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
            'name' => 'sometimes|string|max:150',
            'description' => 'nullable|string',
            'address' => 'sometimes|string|max:255',
            'city' => 'sometimes|string|max:100',
            'district' => 'nullable|string|max:100',
            'phone' => 'nullable|string|max:30',
            'open_time' => 'sometimes|string',
            'close_time' => 'sometimes|string',
            'is_active' => 'sometimes|boolean',
        ]);

        if (isset($data['open_time'])) {
            $data['open_time'] = substr($data['open_time'], 0, 5).':00';
        }
        if (isset($data['close_time'])) {
            $data['close_time'] = substr($data['close_time'], 0, 5).':00';
        }

        $venue->update($data);
        $venue->load('courts.sport');

        return response()->json($this->formatVenueDetail($venue));
    }

    public function destroy(Request $request, int $id): JsonResponse
    {
        $user = $request->user();
        $venue = Venue::find($id);
        if (! $venue) {
            return response()->json(['detail' => 'Venue not found'], 404);
        }
        if ($venue->owner_id !== $user->id && ! $user->hasRole('admin')) {
            return response()->json(['detail' => 'Forbidden: not your venue.'], 403);
        }

        $venue->delete();

        return response()->json(null, 204);
    }
}
