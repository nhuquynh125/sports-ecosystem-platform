<?php

namespace Database\Seeders;

use App\Models\Booking;
use App\Models\ChatRoom;
use App\Models\Court;
use App\Models\MatchEvent;
use App\Models\MatchPlayer;
use App\Models\Notification;
use App\Models\PickupMatch;
use App\Models\PlayerProfile;
use App\Models\Sport;
use App\Models\Team;
use App\Models\TeamMember;
use App\Models\Tournament;
use App\Models\TournamentGroup;
use App\Models\TournamentMatch;
use App\Models\TournamentTeam;
use App\Models\User;
use App\Models\Venue;
use App\Models\Workout;
use App\Services\PerformanceIntegrationService;
use App\Services\SportIQService;
use Illuminate\Database\Seeder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

class EcosystemDemoSeeder extends Seeder
{
    public function run(): void
    {
        if (Venue::exists() && Team::exists() && PickupMatch::exists()) {
            return;
        }

        $owner = User::where('email', 'owner@sporthub.local')->first();
        $player = User::where('email', 'player@sporthub.local')->first();
        $organizer = User::where('email', 'organizer@sporthub.local')->first();
        $coach = User::where('email', 'coach@sporthub.local')->first();
        $athletes = User::where('email', 'like', 'athlete%@example.com')->take(8)->get();

        if (! $owner || ! $player || ! $organizer) {
            return;
        }

        $football = Sport::where('slug', 'football')->first() ?? Sport::first();
        $badminton = Sport::where('slug', 'badminton')->first() ?? $football;
        $basketball = Sport::where('slug', 'basketball')->first() ?? $football;
        if (! $football) {
            return;
        }

        // 1. Player profiles for demo player & athletes
        PlayerProfile::firstOrCreate(
            ['user_id' => $player->id],
            [
                'sport_id' => $football->id,
                'skill_level' => 'intermediate',
                'position' => 'CM',
                'city' => 'Da Nang',
                'bio' => 'Midfielder looking for weekly 5v5 and 7v7 games.',
                'is_visible' => true,
            ]
        );
        foreach ($athletes as $idx => $ath) {
            PlayerProfile::firstOrCreate(
                ['user_id' => $ath->id],
                [
                    'sport_id' => [$football->id, $basketball->id, $badminton->id][$idx % 3],
                    'skill_level' => ['beginner', 'intermediate', 'advanced', 'pro'][$idx % 4],
                    'position' => ['ST', 'CM', 'CB', 'GK'][$idx % 4],
                    'city' => 'Da Nang',
                    'is_visible' => true,
                ]
            );
        }

        // 2. CourtBook: Venues, Courts, Bookings
        $venue1 = Venue::firstOrCreate(
            ['name' => 'Han River Sports Complex'],
            [
                'owner_id' => $owner->id,
                'description' => 'Modern outdoor turf football pitches and indoor badminton courts.',
                'address' => '120 Bach Dang, Hai Chau',
                'city' => 'Da Nang',
                'district' => 'Hai Chau',
                'phone' => '02363888999',
                'open_time' => '06:00:00',
                'close_time' => '22:00:00',
                'is_active' => true,
            ]
        );

        $venue2 = Venue::firstOrCreate(
            ['name' => 'Son Tra Arena Courts'],
            [
                'owner_id' => $owner->id,
                'description' => 'Indoor hardwood basketball & multi-sport courts.',
                'address' => '45 Vo Nguyen Giap, Son Tra',
                'city' => 'Da Nang',
                'district' => 'Son Tra',
                'phone' => '02363777666',
                'open_time' => '06:00:00',
                'close_time' => '22:00:00',
                'is_active' => true,
            ]
        );

        $court1 = Court::firstOrCreate(
            ['venue_id' => $venue1->id, 'name' => 'Pitch A (5v5 Turf)'],
            [
                'sport_id' => $football->id,
                'surface_type' => 'turf',
                'has_lighting' => true,
                'price_per_slot' => 350000,
                'slot_duration_minutes' => 60,
                'is_active' => true,
            ]
        );

        $court2 = Court::firstOrCreate(
            ['venue_id' => $venue1->id, 'name' => 'Badminton Court 1'],
            [
                'sport_id' => $badminton->id,
                'surface_type' => 'wood',
                'has_lighting' => true,
                'price_per_slot' => 120000,
                'slot_duration_minutes' => 60,
                'is_active' => true,
            ]
        );

        $court3 = Court::firstOrCreate(
            ['venue_id' => $venue2->id, 'name' => 'Main Hardwood Court'],
            [
                'sport_id' => $basketball->id,
                'surface_type' => 'wood',
                'has_lighting' => true,
                'price_per_slot' => 400000,
                'slot_duration_minutes' => 60,
                'is_active' => true,
            ]
        );

        $today = Carbon::today();
        $bookingFuture = Booking::firstOrCreate(
            [
                'court_id' => $court1->id,
                'booking_date' => $today->copy()->addDays(2)->toDateString(),
                'time_slot' => '18:00:00',
            ],
            [
                'user_id' => $player->id,
                'duration_slots' => 1,
                'status' => 'confirmed',
                'total_price' => 350000,
                'notes' => 'Friday pickup match court reservation',
            ]
        );

        $bookingPast1 = Booking::firstOrCreate(
            [
                'court_id' => $court2->id,
                'booking_date' => $today->copy()->subDays(5)->toDateString(),
                'time_slot' => '19:00:00',
            ],
            [
                'user_id' => $player->id,
                'duration_slots' => 1,
                'status' => 'completed',
                'total_price' => 120000,
                'notes' => 'Evening badminton doubles',
            ]
        );

        if ($athletes->isNotEmpty()) {
            Booking::firstOrCreate(
                [
                    'court_id' => $court3->id,
                    'booking_date' => $today->copy()->subDays(12)->toDateString(),
                    'time_slot' => '17:00:00',
                ],
                [
                    'user_id' => $athletes[0]->id,
                    'duration_slots' => 1,
                    'status' => 'completed',
                    'total_price' => 400000,
                    'notes' => '3x3 scrimmage',
                ]
            );
        }

        // 3. SportArena: Teams & Tournament
        $team1 = Team::firstOrCreate(
            ['slug' => 'da-nang-united'],
            [
                'name' => 'Da Nang United',
                'sport_id' => $football->id,
                'captain_id' => $player->id,
                'description' => 'Competitive 5v5/7v7 squad based in Hai Chau.',
                'city' => 'Da Nang',
                'is_active' => true,
            ]
        );
        TeamMember::firstOrCreate(['team_id' => $team1->id, 'user_id' => $player->id], ['role' => 'captain']);
        foreach ($athletes->slice(0, 3) as $ath) {
            TeamMember::firstOrCreate(['team_id' => $team1->id, 'user_id' => $ath->id], ['role' => 'member']);
        }

        $captain2 = $athletes->get(3) ?? $coach ?? $owner;
        $team2 = Team::firstOrCreate(
            ['slug' => 'son-tra-strikers'],
            [
                'name' => 'Son Tra Strikers',
                'sport_id' => $football->id,
                'captain_id' => $captain2->id,
                'description' => 'Coastal football club.',
                'city' => 'Da Nang',
                'is_active' => true,
            ]
        );
        TeamMember::firstOrCreate(['team_id' => $team2->id, 'user_id' => $captain2->id], ['role' => 'captain']);
        foreach ($athletes->slice(4, 3) as $ath) {
            TeamMember::firstOrCreate(['team_id' => $team2->id, 'user_id' => $ath->id], ['role' => 'member']);
        }

        $tournament = Tournament::firstOrCreate(
            ['slug' => 'han-river-autumn-cup-2026'],
            [
                'name' => 'Han River Cup 2026',
                'sport_id' => $football->id,
                'organizer_id' => $organizer->id,
                'format' => 'group_stage',
                'status' => 'ongoing',
                'description' => 'City-wide amateur football cup.',
                'city' => 'Da Nang',
                'max_teams' => 8,
                'min_teams' => 2,
                'registration_deadline' => $today->copy()->subDays(3)->toDateString(),
                'start_date' => $today->copy()->subDay()->toDateString(),
                'end_date' => $today->copy()->addDays(14)->toDateString(),
                'entry_fee' => 500000,
                'prize_description' => '10,000,000 VND + Trophy',
            ]
        );

        TournamentTeam::firstOrCreate(
            ['tournament_id' => $tournament->id, 'team_id' => $team1->id],
            ['status' => 'approved', 'approved_by' => $organizer->id, 'approved_at' => now()]
        );
        TournamentTeam::firstOrCreate(
            ['tournament_id' => $tournament->id, 'team_id' => $team2->id],
            ['status' => 'approved', 'approved_by' => $organizer->id, 'approved_at' => now()]
        );

        $groupA = TournamentGroup::firstOrCreate(['tournament_id' => $tournament->id, 'name' => 'Group A']);
        DB::table('group_teams')->insertOrIgnore([
            ['group_id' => $groupA->id, 'team_id' => $team1->id],
            ['group_id' => $groupA->id, 'team_id' => $team2->id],
        ]);

        if (! TournamentMatch::where('tournament_id', $tournament->id)->exists()) {
            $tMatch = TournamentMatch::create([
                'tournament_id' => $tournament->id,
                'group_id' => $groupA->id,
                'home_team_id' => $team1->id,
                'away_team_id' => $team2->id,
                'court_id' => $court1->id,
                'match_date' => $today->copy()->subDay()->toDateString(),
                'time_slot' => '18:00:00',
                'home_score' => 3,
                'away_score' => 1,
                'status' => 'completed',
            ]);
            MatchEvent::create([
                'match_id' => $tMatch->id,
                'player_id' => $player->id,
                'team_id' => $team1->id,
                'event_type' => 'goal',
                'minute' => 24,
            ]);
            app(PerformanceIntegrationService::class)->recordTournamentMatchResult(
                $tMatch,
                (int) $football->id,
                false,
                [],
                [$player->id => 1]
            );
        }

        // 4. SportHub: Pickup Matches (one linked to $bookingFuture!)
        if (! PickupMatch::exists()) {
            $room1 = ChatRoom::create(['type' => 'direct', 'name' => 'Friday Night 5v5 at Han River', 'created_by' => $player->id]);
            DB::table('chat_room_members')->insertOrIgnore(['room_id' => $room1->id, 'user_id' => $player->id, 'joined_at' => now()]);

            $match1 = PickupMatch::create([
                'host_id' => $player->id,
                'sport_id' => $football->id,
                'title' => 'Friday Night 5v5 at Han River',
                'description' => 'Friendly turf game on booked Pitch A.',
                'area' => 'Hai Chau, Da Nang',
                'location_detail' => "{$venue1->name} - {$court1->name}",
                'match_date' => $bookingFuture->booking_date->toDateString(),
                'time_slot' => '18:00:00',
                'duration_minutes' => 60,
                'max_players' => 10,
                'skill_level' => 'intermediate',
                'status' => 'open',
                'chat_room_id' => $room1->id,
                'booking_id' => $bookingFuture->id,
            ]);
            MatchPlayer::create(['match_id' => $match1->id, 'user_id' => $player->id, 'status' => 'joined', 'attended' => false]);
            foreach ($athletes->slice(0, 2) as $ath) {
                MatchPlayer::create(['match_id' => $match1->id, 'user_id' => $ath->id, 'status' => 'joined', 'attended' => false]);
                DB::table('chat_room_members')->insertOrIgnore(['room_id' => $room1->id, 'user_id' => $ath->id, 'joined_at' => now()]);
            }

            $room2 = ChatRoom::create(['type' => 'direct', 'name' => 'Weekend Badminton Doubles', 'created_by' => $player->id]);
            DB::table('chat_room_members')->insertOrIgnore(['room_id' => $room2->id, 'user_id' => $player->id, 'joined_at' => now()]);
            $match2 = PickupMatch::create([
                'host_id' => $player->id,
                'sport_id' => $badminton->id,
                'title' => 'Weekend Badminton Doubles',
                'description' => 'Completed doubles session.',
                'area' => 'Hai Chau, Da Nang',
                'location_detail' => "{$venue1->name} - {$court2->name}",
                'match_date' => $bookingPast1->booking_date->toDateString(),
                'time_slot' => '19:00:00',
                'duration_minutes' => 60,
                'max_players' => 4,
                'skill_level' => 'intermediate',
                'status' => 'completed',
                'chat_room_id' => $room2->id,
                'booking_id' => $bookingPast1->id,
            ]);
            MatchPlayer::create(['match_id' => $match2->id, 'user_id' => $player->id, 'status' => 'joined', 'attended' => true]);
        }

        // 5. SportIQ: Sample Workouts for demo player
        if (! Workout::where('user_id', $player->id)->exists()) {
            Workout::create([
                'user_id' => $player->id,
                'sport_id' => $football->id,
                'workout_date' => $today->copy()->subDays(2)->toDateString(),
                'workout_type' => 'interval',
                'duration_minutes' => 45,
                'distance_km' => 6.5,
                'notes' => 'Pre-match sprint conditioning',
            ]);
            app(SportIQService::class)->refreshForWorkoutChange($player->id, (int) $football->id);
        }

        // 6. Welcome notification for demo player
        if (! Notification::where('user_id', $player->id)->exists()) {
            Notification::create([
                'user_id' => $player->id,
                'type' => 'booking_confirmed',
                'title' => 'Court booking confirmed',
                'body' => "Your booking at {$venue1->name} ({$court1->name}) is confirmed.",
                'data' => ['booking_id' => $bookingFuture->id, 'deep_link' => '/bookings/me'],
                'is_read' => false,
            ]);
        }
    }
}
