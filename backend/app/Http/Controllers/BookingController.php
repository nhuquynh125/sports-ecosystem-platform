<?php

namespace App\Http\Controllers;

use App\Models\Booking;
use App\Models\Court;
use App\Models\Notification;
use App\Models\Venue;
use Carbon\Carbon;
use Illuminate\Database\QueryException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class BookingController extends Controller
{
    public static function formatBooking(Booking $b): array
    {
        $b->loadMissing(['court.sport', 'court.venue']);
        $court = $b->court;
        $venue = $court?->venue;

        $dateStr = $b->booking_date instanceof \DateTimeInterface
            ? $b->booking_date->format('Y-m-d')
            : substr((string) $b->booking_date, 0, 10);
        $slotStr = substr((string) $b->time_slot, 0, 5).':00';
        $slotMinutes = max(30, (int) ($court?->slot_duration_minutes ?? 60)) * max(1, (int) ($b->duration_slots ?? 1));
        $endTime = Carbon::parse($dateStr.' '.$slotStr)->addMinutes($slotMinutes)->format('H:i:s');

        return [
            'id' => $b->id,
            'booking_code' => 'BK-'.str_pad((string) $b->id, 6, '0', STR_PAD_LEFT),
            'court_id' => $b->court_id,
            'court' => $court ? VenueController::formatCourt($court) : null,
            'user_id' => $b->user_id,
            'booking_date' => $dateStr,
            'time_slot' => $slotStr,
            'end_time' => $endTime,
            'total_price' => (float) ($b->total_price ?? $court?->price_per_slot ?? 0),
            'status' => $b->status,
            'note' => $b->notes,
            'cancelled_at' => $b->status === 'cancelled' ? $b->updated_at?->toIso8601String() : null,
            'cancel_reason' => null,
            'created_at' => $b->created_at?->toIso8601String(),
            'updated_at' => $b->updated_at?->toIso8601String(),
            'venue_id' => $venue?->id,
            'venue_name' => $venue?->name ?? '',
            'venue_address' => $venue?->address ?? '',
            'venue_city' => $venue?->city ?? '',
            'court_name' => $court?->name ?? '',
        ];
    }

    public function index(Request $request): JsonResponse
    {
        return $this->mine($request);
    }

    public function mine(Request $request): JsonResponse
    {
        $user = $request->user();
        $page = max(1, (int) $request->input('page', 1));
        $pageSize = min(100, max(1, (int) $request->input('page_size', 20)));

        $query = Booking::with(['court.sport', 'court.venue'])
            ->where('user_id', $user->id)
            ->when($request->filled('status'), fn ($q) => $q->where('status', $request->input('status')))
            ->orderByDesc('booking_date')
            ->orderByDesc('time_slot');

        $paginator = $query->paginate($pageSize, ['*'], 'page', $page);

        return response()->json([
            'items' => $paginator->getCollection()->map(fn ($b) => self::formatBooking($b))->values(),
            'total' => $paginator->total(),
            'page' => $paginator->currentPage(),
            'page_size' => $paginator->perPage(),
        ]);
    }

    public function venueBookings(Request $request, int $venueId): JsonResponse
    {
        $user = $request->user();
        $venue = Venue::find($venueId);
        if (! $venue) {
            return response()->json(['detail' => 'Venue not found'], 404);
        }
        if ($venue->owner_id !== $user->id && ! $user->hasRole('admin')) {
            return response()->json(['detail' => 'Forbidden: not your venue.'], 403);
        }

        $page = max(1, (int) $request->input('page', 1));
        $pageSize = min(100, max(1, (int) $request->input('page_size', 20)));

        $query = Booking::with(['court.sport', 'court.venue'])
            ->whereHas('court', fn ($q) => $q->where('venue_id', $venueId))
            ->orderByDesc('booking_date')
            ->orderByDesc('time_slot');

        $paginator = $query->paginate($pageSize, ['*'], 'page', $page);

        return response()->json([
            'items' => $paginator->getCollection()->map(fn ($b) => self::formatBooking($b))->values(),
            'total' => $paginator->total(),
            'page' => $paginator->currentPage(),
            'page_size' => $paginator->perPage(),
        ]);
    }

    public function show(Request $request, int $id): JsonResponse
    {
        $user = $request->user();
        $booking = Booking::with(['court.sport', 'court.venue'])->find($id);
        if (! $booking) {
            return response()->json(['detail' => 'Booking not found'], 404);
        }

        $isOwner = $booking->court?->venue?->owner_id === $user->id;
        if ($booking->user_id !== $user->id && ! $isOwner && ! $user->hasRole('admin')) {
            return response()->json(['detail' => 'Forbidden.'], 403);
        }

        return response()->json(self::formatBooking($booking));
    }

    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'court_id' => 'required|integer|exists:courts,id',
            'booking_date' => 'required|date_format:Y-m-d|after_or_equal:today',
            'time_slot' => 'required|string|regex:/^\d{2}:\d{2}(:\d{2})?$/',
            'duration_slots' => 'nullable|integer|min:1|max:6',
            'note' => 'nullable|string|max:500',
            'notes' => 'nullable|string|max:500',
        ]);

        $user = $request->user();
        $court = Court::with(['venue', 'sport'])->findOrFail($data['court_id']);
        $slotNormalized = substr($data['time_slot'], 0, 5).':00';
        $durationSlots = (int) ($data['duration_slots'] ?? 1);
        $notes = $data['note'] ?? $data['notes'] ?? null;

        try {
            return DB::transaction(function () use ($data, $user, $court, $slotNormalized, $durationSlots, $notes) {
                $existing = Booking::where('court_id', $court->id)
                    ->whereDate('booking_date', $data['booking_date'])
                    ->where('time_slot', $slotNormalized)
                    ->whereIn('status', ['confirmed', 'completed'])
                    ->lockForUpdate()
                    ->first();

                if ($existing) {
                    return response()->json(['detail' => 'This time slot is already booked.'], 409);
                }

                $booking = Booking::create([
                    'court_id' => $court->id,
                    'user_id' => $user->id,
                    'booking_date' => $data['booking_date'],
                    'time_slot' => $slotNormalized,
                    'duration_slots' => $durationSlots,
                    'status' => 'confirmed',
                    'total_price' => (float) ($court->price_per_slot ?? 0) * $durationSlots,
                    'notes' => $notes,
                ]);

                $code = 'BK-'.str_pad((string) $booking->id, 6, '0', STR_PAD_LEFT);
                $venueName = $court->venue?->name ?? 'Venue';
                $hhmm = substr($slotNormalized, 0, 5);

                Notification::create([
                    'user_id' => $user->id,
                    'type' => 'booking_confirmed',
                    'title' => 'Court booking confirmed',
                    'body' => "Your booking {$code} at {$venueName} ({$court->name}) on {$data['booking_date']} at {$hhmm} is confirmed.",
                    'data' => [
                        'booking_id' => $booking->id,
                        'booking_code' => $code,
                        'court_id' => $court->id,
                        'venue_id' => $court->venue_id,
                        'deep_link' => '/bookings/me',
                    ],
                    'is_read' => false,
                ]);

                if ($court->venue && $court->venue->owner_id !== $user->id) {
                    Notification::create([
                        'user_id' => $court->venue->owner_id,
                        'type' => 'booking_received',
                        'title' => 'New court booking',
                        'body' => "{$user->full_name} booked {$court->name} on {$data['booking_date']} at {$hhmm} ({$code}).",
                        'data' => [
                            'booking_id' => $booking->id,
                            'court_id' => $court->id,
                            'venue_id' => $court->venue_id,
                            'deep_link' => '/owner/venues',
                        ],
                        'is_read' => false,
                    ]);
                }

                return response()->json(self::formatBooking($booking->load(['court.sport', 'court.venue'])), 201);
            });
        } catch (QueryException $e) {
            if (str_contains($e->getMessage(), '23505') || str_contains($e->getMessage(), 'uq_bookings') || str_contains($e->getMessage(), 'UNIQUE')) {
                return response()->json(['detail' => 'This time slot is already booked.'], 409);
            }
            throw $e;
        }
    }

    public function destroy(Request $request, int $id): JsonResponse
    {
        $user = $request->user();
        $booking = Booking::with('court.venue')->find($id);
        if (! $booking) {
            return response()->json(['detail' => 'Booking not found'], 404);
        }

        $isOwner = $booking->court?->venue?->owner_id === $user->id;
        if ($booking->user_id !== $user->id && ! $isOwner && ! $user->hasRole('admin')) {
            return response()->json(['detail' => 'Forbidden: cannot cancel this booking.'], 403);
        }

        if (in_array($booking->status, ['cancelled', 'completed'], true)) {
            return response()->json(['detail' => 'Booking cannot be cancelled in its current state.'], 400);
        }

        $booking->update(['status' => 'cancelled']);

        return response()->json(self::formatBooking($booking->fresh(['court.sport', 'court.venue'])));
    }
}
