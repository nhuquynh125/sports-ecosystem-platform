<?php

namespace Tests\Feature;

use App\Models\Booking;
use App\Models\Court;
use App\Models\Notification;
use App\Models\Sport;
use App\Models\Venue;
use Illuminate\Database\QueryException;
use Illuminate\Support\Carbon;

class CourtBookTest extends FeatureTestCase
{
    public function test_venue_listing_filters_by_city_sport_and_search_query(): void
    {
        $football = Sport::where('slug', 'football')->firstOrFail();
        $badminton = Sport::where('slug', 'badminton')->firstOrFail();
        [$owner] = $this->makeUserWithRole('venue_owner', 'cb_owner');
        [, $playerToken] = $this->makeUserWithRole('player', 'cb_list');

        $tag = 'UniqueArena'.uniqid();
        $v1 = Venue::create([
            'owner_id' => $owner->id,
            'name' => "Bach Dang {$tag}",
            'address' => '100 Bach Dang',
            'city' => 'Da Nang',
            'open_time' => '06:00:00',
            'close_time' => '22:00:00',
            'is_active' => true,
        ]);
        Court::create([
            'venue_id' => $v1->id,
            'sport_id' => $football->id,
            'name' => 'Pitch 1',
            'surface_type' => 'turf',
            'price_per_slot' => 300000,
            'slot_duration_minutes' => 60,
            'is_active' => true,
        ]);

        $v2 = Venue::create([
            'owner_id' => $owner->id,
            'name' => 'Hanoi Shuttle Hall '.uniqid(),
            'address' => '10 Giang Vo',
            'city' => 'Ha Noi',
            'open_time' => '06:00:00',
            'close_time' => '22:00:00',
            'is_active' => true,
        ]);
        Court::create([
            'venue_id' => $v2->id,
            'sport_id' => $badminton->id,
            'name' => 'Court B1',
            'surface_type' => 'wood',
            'price_per_slot' => 120000,
            'slot_duration_minutes' => 60,
            'is_active' => true,
        ]);

        $res = $this->withHeader('Authorization', "Bearer {$playerToken}")
            ->getJson("/api/v1/venues?city=Da%20Nang&sport_id={$football->id}&q=".urlencode($tag));

        $res->assertOk()
            ->assertJsonPath('total', 1)
            ->assertJsonPath('items.0.id', $v1->id)
            ->assertJsonPath('items.0.court_count', 1);
    }

    public function test_venue_availability_marks_booked_and_available_slots(): void
    {
        $football = Sport::where('slug', 'football')->firstOrFail();
        [$owner] = $this->makeUserWithRole('venue_owner', 'cb_avail_o');
        [$player, $playerToken] = $this->makeUserWithRole('player', 'cb_avail_p');

        $venue = Venue::create([
            'owner_id' => $owner->id,
            'name' => 'Avail Stadium '.uniqid(),
            'address' => '55 Le Loi',
            'city' => 'Da Nang',
            'open_time' => '17:00:00',
            'close_time' => '20:00:00',
            'is_active' => true,
        ]);
        $court = Court::create([
            'venue_id' => $venue->id,
            'sport_id' => $football->id,
            'name' => 'Main Pitch',
            'price_per_slot' => 250000,
            'slot_duration_minutes' => 60,
            'is_active' => true,
        ]);

        $date = Carbon::today()->addDays(5)->toDateString();
        Booking::create([
            'court_id' => $court->id,
            'user_id' => $player->id,
            'booking_date' => $date,
            'time_slot' => '18:00:00',
            'duration_slots' => 1,
            'status' => 'confirmed',
            'total_price' => 250000,
        ]);

        $res = $this->withHeader('Authorization', "Bearer {$playerToken}")
            ->getJson("/api/v1/venues/{$venue->id}/availability?date={$date}");

        $res->assertOk()
            ->assertJsonPath('venue_id', $venue->id)
            ->assertJsonCount(3, 'courts.0.slots');

        $slots = collect($res->json('courts.0.slots'))->keyBy('start_time');
        $this->assertSame('available', $slots['17:00:00']['status']);
        $this->assertSame('booked', $slots['18:00:00']['status']);
        $this->assertSame('available', $slots['19:00:00']['status']);
    }

    public function test_create_booking_calculates_price_and_notifies_player_and_owner(): void
    {
        $football = Sport::where('slug', 'football')->firstOrFail();
        [$owner] = $this->makeUserWithRole('venue_owner', 'cb_book_o');
        [$player, $playerToken] = $this->makeUserWithRole('player', 'cb_book_p');

        $venue = Venue::create([
            'owner_id' => $owner->id,
            'name' => 'Son Tra Pitch '.uniqid(),
            'address' => '12 Vo Van Kiet',
            'city' => 'Da Nang',
            'open_time' => '06:00:00',
            'close_time' => '22:00:00',
            'is_active' => true,
        ]);
        $court = Court::create([
            'venue_id' => $venue->id,
            'sport_id' => $football->id,
            'name' => 'Field A',
            'price_per_slot' => 200000,
            'slot_duration_minutes' => 60,
            'is_active' => true,
        ]);

        $date = Carbon::today()->addDays(4)->toDateString();
        $res = $this->withHeader('Authorization', "Bearer {$playerToken}")
            ->postJson('/api/v1/bookings', [
                'court_id' => $court->id,
                'booking_date' => $date,
                'time_slot' => '19:00',
                'duration_slots' => 2,
                'note' => 'Friendly 7v7',
            ]);

        $res->assertCreated()
            ->assertJsonPath('status', 'confirmed')
            ->assertJsonPath('total_price', 400000)
            ->assertJsonPath('venue_id', $venue->id);

        $this->assertTrue(Notification::where('user_id', $player->id)->where('type', 'booking_confirmed')->exists());
        $this->assertTrue(Notification::where('user_id', $owner->id)->where('type', 'booking_received')->exists());
    }

    public function test_strict_double_booking_rejection_returns_409_and_is_enforced_by_db(): void
    {
        $football = Sport::where('slug', 'football')->firstOrFail();
        [$owner] = $this->makeUserWithRole('venue_owner', 'cb_dbl_o');
        [$p1, $p1Token] = $this->makeUserWithRole('player', 'cb_dbl_p1');
        [, $p2Token] = $this->makeUserWithRole('player', 'cb_dbl_p2');

        $venue = Venue::create([
            'owner_id' => $owner->id,
            'name' => 'Lock Arena '.uniqid(),
            'address' => '99 Nguyen Van Linh',
            'city' => 'Da Nang',
            'open_time' => '06:00:00',
            'close_time' => '22:00:00',
            'is_active' => true,
        ]);
        $court = Court::create([
            'venue_id' => $venue->id,
            'sport_id' => $football->id,
            'name' => 'Court 1',
            'price_per_slot' => 180000,
            'slot_duration_minutes' => 60,
            'is_active' => true,
        ]);

        $date = Carbon::today()->addDays(6)->toDateString();

        $this->withHeader('Authorization', "Bearer {$p1Token}")
            ->postJson('/api/v1/bookings', [
                'court_id' => $court->id,
                'booking_date' => $date,
                'time_slot' => '20:00',
            ])
            ->assertCreated();

        // API rejects overlapping booking with 409 Conflict
        $this->withHeader('Authorization', "Bearer {$p2Token}")
            ->postJson('/api/v1/bookings', [
                'court_id' => $court->id,
                'booking_date' => $date,
                'time_slot' => '20:00',
            ])
            ->assertStatus(409);

        // Database unique index also rejects raw duplicate active booking
        $this->expectException(QueryException::class);
        Booking::create([
            'court_id' => $court->id,
            'user_id' => $p1->id,
            'booking_date' => $date,
            'time_slot' => '20:00:00',
            'status' => 'confirmed',
        ]);
    }

    public function test_cancelling_booking_enforces_ownership_and_frees_slot_for_rebooking(): void
    {
        $football = Sport::where('slug', 'football')->firstOrFail();
        [$owner] = $this->makeUserWithRole('venue_owner', 'cb_can_o');
        [, $p1Token] = $this->makeUserWithRole('player', 'cb_can_p1');
        [, $p2Token] = $this->makeUserWithRole('player', 'cb_can_p2');

        $venue = Venue::create([
            'owner_id' => $owner->id,
            'name' => 'Cancel Arena '.uniqid(),
            'address' => '11 Dien Bien Phu',
            'city' => 'Da Nang',
            'open_time' => '06:00:00',
            'close_time' => '22:00:00',
            'is_active' => true,
        ]);
        $court = Court::create([
            'venue_id' => $venue->id,
            'sport_id' => $football->id,
            'name' => 'Court C',
            'price_per_slot' => 150000,
            'slot_duration_minutes' => 60,
            'is_active' => true,
        ]);

        $date = Carbon::today()->addDays(7)->toDateString();

        $bookingId = $this->withHeader('Authorization', "Bearer {$p1Token}")
            ->postJson('/api/v1/bookings', [
                'court_id' => $court->id,
                'booking_date' => $date,
                'time_slot' => '18:00',
            ])
            ->assertCreated()
            ->json('id');

        // Another player cannot cancel p1's booking
        $this->withHeader('Authorization', "Bearer {$p2Token}")
            ->deleteJson("/api/v1/bookings/{$bookingId}")
            ->assertForbidden();

        // Owner of booking cancels -> status becomes cancelled
        $this->withHeader('Authorization', "Bearer {$p1Token}")
            ->deleteJson("/api/v1/bookings/{$bookingId}")
            ->assertOk()
            ->assertJsonPath('status', 'cancelled');

        // Released slot can now be booked by p2
        $this->withHeader('Authorization', "Bearer {$p2Token}")
            ->postJson('/api/v1/bookings', [
                'court_id' => $court->id,
                'booking_date' => $date,
                'time_slot' => '18:00',
            ])
            ->assertCreated()
            ->assertJsonPath('status', 'confirmed');
    }
}
