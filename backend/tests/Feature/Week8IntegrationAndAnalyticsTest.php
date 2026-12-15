<?php

namespace Tests\Feature;

use App\Models\AthleteProfile;
use App\Models\Court;
use App\Models\Notification;
use App\Models\PerformanceMetric;
use App\Models\Role;
use App\Models\Sport;
use App\Models\Team;
use App\Models\TeamMember;
use App\Models\Tournament;
use App\Models\TournamentMatch;
use App\Models\TournamentTeam;
use App\Models\User;
use App\Models\Venue;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Hash;
use PHPOpenSourceSaver\JWTAuth\Facades\JWTAuth;

class Week8IntegrationAndAnalyticsTest extends FeatureTestCase
{
    private function makeUser(string $roleName, string $prefix = 'u'): array
    {
        $suffix = uniqid();
        $user = User::create([
            'email' => "{$prefix}_{$suffix}@example.com",
            'username' => "{$prefix}_{$suffix}",
            'password_hash' => Hash::make('Password123!'),
            'full_name' => ucfirst($prefix)." {$suffix}",
            'is_active' => true,
            'allow_scouting' => true,
        ]);

        $role = Role::firstOrCreate(['name' => $roleName]);
        $user->roles()->attach($role->id, ['assigned_at' => now()]);
        $user->load('roles');

        $token = JWTAuth::fromUser($user);

        return [$user, $token];
    }

    public function test_end_to_end_book_court_linked_match_complete_rate_updates_profile_metrics(): void
    {
        $sport = Sport::where('slug', 'football')->first() ?? Sport::firstOrFail();
        [$owner] = $this->makeUser('venue_owner', 'owner');
        [$host, $hostToken] = $this->makeUser('player', 'host');
        [$guest, $guestToken] = $this->makeUser('player', 'guest');

        $venue = Venue::create([
            'owner_id' => $owner->id,
            'name' => 'Integration Test Arena',
            'address' => '10 Tran Phu',
            'city' => 'Da Nang',
            'open_time' => '06:00:00',
            'close_time' => '22:00:00',
            'is_active' => true,
        ]);

        $court = Court::create([
            'venue_id' => $venue->id,
            'sport_id' => $sport->id,
            'name' => 'Turf Pitch 1',
            'surface_type' => 'turf',
            'has_lighting' => true,
            'price_per_slot' => 250000,
            'slot_duration_minutes' => 60,
            'is_active' => true,
        ]);

        $date = Carbon::today()->addDays(3)->toDateString();

        // 1. Book Court
        $bookRes = $this->withHeader('Authorization', "Bearer {$hostToken}")
            ->postJson('/api/v1/bookings', [
                'court_id' => $court->id,
                'booking_date' => $date,
                'time_slot' => '18:00',
            ]);

        $bookRes->assertCreated()
            ->assertJsonPath('status', 'confirmed')
            ->assertJsonPath('venue_name', 'Integration Test Arena')
            ->assertJsonPath('court_name', 'Turf Pitch 1');

        $bookingId = $bookRes->json('id');

        $this->assertTrue(
            Notification::where('user_id', $host->id)
                ->where('type', 'booking_confirmed')
                ->exists()
        );

        // 2. Create Linked Match
        $matchRes = $this->withHeader('Authorization', "Bearer {$hostToken}")
            ->postJson('/api/v1/matches', [
                'sport_id' => $sport->id,
                'title' => 'Linked Court 5v5',
                'area' => 'Da Nang',
                'skill_level' => 'intermediate',
                'match_date' => $date,
                'time_slot' => '18:00',
                'max_players' => 10,
                'booking_id' => $bookingId,
            ]);

        $matchRes->assertCreated()
            ->assertJsonPath('booking_id', $bookingId)
            ->assertJsonPath('booking.venue_name', 'Integration Test Arena')
            ->assertJsonPath('booking.court_name', 'Turf Pitch 1');

        $matchId = $matchRes->json('id');

        // Verify Match Detail includes linked booking
        $this->withHeader('Authorization', "Bearer {$guestToken}")
            ->getJson("/api/v1/matches/{$matchId}")
            ->assertOk()
            ->assertJsonPath('booking.id', $bookingId)
            ->assertJsonPath('booking.venue_name', 'Integration Test Arena');

        // 3. Guest joins match -> match_joined notification created for host
        $this->withHeader('Authorization', "Bearer {$guestToken}")
            ->postJson("/api/v1/matches/{$matchId}/join")
            ->assertCreated();

        $this->assertTrue(
            Notification::where('user_id', $host->id)
                ->where('type', 'match_joined')
                ->exists()
        );

        // 4. Host completes match -> increments matches_played for host & guest
        $this->withHeader('Authorization', "Bearer {$hostToken}")
            ->putJson("/api/v1/matches/{$matchId}", ['status' => 'completed'])
            ->assertOk()
            ->assertJsonPath('status', 'completed');

        // 5. Host rates guest -> increments wins (>=4) and goals_or_points
        $this->withHeader('Authorization', "Bearer {$hostToken}")
            ->postJson("/api/v1/matches/{$matchId}/ratings", [
                'rated_user_id' => $guest->id,
                'skill_score' => 5,
                'punctuality_score' => 5,
                'comment' => 'Great play!',
            ])
            ->assertCreated();

        $guestSportMetric = PerformanceMetric::where('user_id', $guest->id)
            ->where('sport_id', $sport->id)
            ->first();
        $this->assertNotNull($guestSportMetric);
        $this->assertSame(1, $guestSportMetric->matches_played);
        $this->assertSame(1, $guestSportMetric->wins);
        $this->assertSame(5, $guestSportMetric->goals_or_points);

        // 6. GET /api/v1/users/me reflects updated performance_metrics
        $this->withHeader('Authorization', "Bearer {$guestToken}")
            ->getJson('/api/v1/users/me')
            ->assertOk()
            ->assertJsonPath('performance_metrics.overall.matches_played', 1)
            ->assertJsonPath('performance_metrics.overall.wins', 1)
            ->assertJsonPath('performance_metrics.overall.goals_or_points', 5);
    }

    public function test_tournament_registration_notifications_and_result_metrics_and_profile_teams(): void
    {
        $sport = Sport::where('slug', 'football')->first() ?? Sport::firstOrFail();
        [$organizer, $orgToken] = $this->makeUser('organizer', 'org');
        [$p1, $p1Token] = $this->makeUser('player', 'p1');
        [$p2] = $this->makeUser('player', 'p2');

        $teamA = Team::create([
            'name' => 'Alpha FC '.uniqid(),
            'slug' => 'alpha-fc-'.uniqid(),
            'sport_id' => $sport->id,
            'captain_id' => $p1->id,
            'city' => 'Da Nang',
            'is_active' => true,
        ]);
        TeamMember::create(['team_id' => $teamA->id, 'user_id' => $p1->id, 'role' => 'captain']);

        $teamB = Team::create([
            'name' => 'Beta FC '.uniqid(),
            'slug' => 'beta-fc-'.uniqid(),
            'sport_id' => $sport->id,
            'captain_id' => $p2->id,
            'city' => 'Da Nang',
            'is_active' => true,
        ]);
        TeamMember::create(['team_id' => $teamB->id, 'user_id' => $p2->id, 'role' => 'captain']);

        $tournament = Tournament::create([
            'name' => 'Cup '.uniqid(),
            'slug' => 'cup-'.uniqid(),
            'sport_id' => $sport->id,
            'organizer_id' => $organizer->id,
            'format' => 'round_robin',
            'status' => 'open',
            'min_teams' => 2,
            'entry_fee' => 0,
        ]);

        TournamentTeam::create(['tournament_id' => $tournament->id, 'team_id' => $teamA->id, 'status' => 'pending']);
        TournamentTeam::create(['tournament_id' => $tournament->id, 'team_id' => $teamB->id, 'status' => 'pending']);

        // Approve Team A, Reject Team B -> notifications created
        $this->withHeader('Authorization', "Bearer {$orgToken}")
            ->patchJson("/api/v1/tournaments/{$tournament->id}/registrations/{$teamA->id}", ['action' => 'approve'])
            ->assertOk()
            ->assertJsonPath('registration_status', 'approved');

        $this->withHeader('Authorization', "Bearer {$orgToken}")
            ->patchJson("/api/v1/tournaments/{$tournament->id}/registrations/{$teamB->id}", [
                'action' => 'reject',
                'rejection_reason' => 'Incomplete roster',
            ])
            ->assertOk()
            ->assertJsonPath('registration_status', 'rejected');

        $this->assertTrue(Notification::where('user_id', $p1->id)->where('type', 'tournament_registration_approved')->exists());
        $this->assertTrue(Notification::where('user_id', $p2->id)->where('type', 'tournament_registration_rejected')->exists());

        // Create tournament match & record result with goal event
        $tMatch = TournamentMatch::create([
            'tournament_id' => $tournament->id,
            'home_team_id' => $teamA->id,
            'away_team_id' => $teamB->id,
            'match_date' => Carbon::today()->toDateString(),
            'time_slot' => '19:00:00',
            'status' => 'scheduled',
        ]);

        $this->withHeader('Authorization', "Bearer {$orgToken}")
            ->patchJson("/api/v1/tournaments/{$tournament->id}/matches/{$tMatch->id}/result", [
                'home_score' => 2,
                'away_score' => 0,
                'events' => [
                    ['player_id' => $p1->id, 'team_id' => $teamA->id, 'event_type' => 'goal', 'minute' => 15],
                    ['player_id' => $p1->id, 'team_id' => $teamA->id, 'event_type' => 'goal', 'minute' => 42],
                ],
            ])
            ->assertOk()
            ->assertJsonPath('status', 'completed');

        // Verify GET /api/v1/users/me includes team, tournament history, and metrics
        $meRes = $this->withHeader('Authorization', "Bearer {$p1Token}")
            ->getJson('/api/v1/users/me');

        $meRes->assertOk()
            ->assertJsonPath('teams.0.id', $teamA->id)
            ->assertJsonPath('tournaments.0.id', $tournament->id)
            ->assertJsonPath('performance_metrics.overall.matches_played', 1)
            ->assertJsonPath('performance_metrics.overall.wins', 1)
            ->assertJsonPath('performance_metrics.overall.goals_or_points', 2);
    }

    public function test_scouting_report_notification_and_admin_analytics_endpoint(): void
    {
        $this->ensureScoutReferenceData();
        [$player] = $this->makeUser('player', 'scout_target');
        [$coach, $coachToken] = $this->makeUser('coach', 'coach');
        [$admin, $adminToken] = $this->makeUser('admin', 'adm');

        $profile = AthleteProfile::create([
            'user_id' => $player->id,
            'age' => 21,
            'gender' => 'male',
            'height_cm' => 178,
            'weight_kg' => 70,
            'sprint_100m_sec' => 12.1,
            'run_5km_min' => 22.0,
            'vertical_jump_cm' => 54,
            'agility_sec' => 10.4,
            'endurance_level' => 8,
        ]);

        // Scouting evaluation creates notification
        $this->withHeader('Authorization', "Bearer {$coachToken}")
            ->postJson('/api/v1/scout/evaluate', ['athlete_profile_id' => $profile->id])
            ->assertCreated();

        $this->assertTrue(
            Notification::where('user_id', $player->id)
                ->where('type', 'scouting_report_generated')
                ->exists()
        );

        // Non-admin blocked from /admin/analytics
        $this->withHeader('Authorization', "Bearer {$coachToken}")
            ->getJson('/api/v1/admin/analytics')
            ->assertForbidden();

        // Admin receives full analytics payload
        $analyticsRes = $this->withHeader('Authorization', "Bearer {$adminToken}")
            ->getJson('/api/v1/admin/analytics');

        $analyticsRes->assertOk()
            ->assertJsonStructure([
                'summary' => [
                    'total_users',
                    'active_users',
                    'total_bookings',
                    'confirmed_bookings',
                    'total_booking_revenue',
                    'matches_created',
                    'completed_matches',
                    'active_tournaments',
                    'total_tournaments',
                    'total_teams',
                ],
                'users_by_role',
                'bookings_per_week',
                'matches_per_week',
                'matches_by_status',
                'tournaments_by_status',
                'module_adoption',
            ]);

        $this->assertCount(6, $analyticsRes->json('module_adoption'));
        $this->assertCount(8, $analyticsRes->json('bookings_per_week'));
        $this->assertCount(8, $analyticsRes->json('matches_per_week'));
    }
}
