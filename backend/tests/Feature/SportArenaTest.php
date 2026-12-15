<?php

namespace Tests\Feature;

use App\Models\Court;
use App\Models\Notification;
use App\Models\Sport;
use App\Models\Team;
use App\Models\TeamMember;
use App\Models\Tournament;
use App\Models\TournamentMatch;
use App\Models\TournamentTeam;
use App\Models\Venue;
use Illuminate\Support\Carbon;

class SportArenaTest extends FeatureTestCase
{
    public function test_team_creation_and_member_management_enforce_captain_and_duplicate_rules(): void
    {
        $football = Sport::where('slug', 'football')->firstOrFail();
        [$captain, $capToken] = $this->makeUserWithRole('player', 'sa_cap');
        [$member, $memToken] = $this->makeUserWithRole('player', 'sa_mem');

        $teamRes = $this->withHeader('Authorization', "Bearer {$capToken}")
            ->postJson('/api/v1/teams', [
                'name' => 'Dragons FC '.uniqid(),
                'sport_id' => $football->id,
                'city' => 'Da Nang',
            ])
            ->assertCreated()
            ->assertJsonPath('captain.id', $captain->id)
            ->assertJsonPath('member_count', 1);

        $teamId = $teamRes->json('id');

        // Non-captain cannot add members
        $this->withHeader('Authorization', "Bearer {$memToken}")
            ->postJson("/api/v1/teams/{$teamId}/members", ['user_id' => $member->id])
            ->assertForbidden();

        // Captain adds member
        $this->withHeader('Authorization', "Bearer {$capToken}")
            ->postJson("/api/v1/teams/{$teamId}/members", ['user_id' => $member->id])
            ->assertCreated()
            ->assertJsonPath('role', 'member');

        // Duplicate add returns 409
        $this->withHeader('Authorization', "Bearer {$capToken}")
            ->postJson("/api/v1/teams/{$teamId}/members", ['user_id' => $member->id])
            ->assertStatus(409);

        // Cannot remove captain
        $this->withHeader('Authorization', "Bearer {$capToken}")
            ->deleteJson("/api/v1/teams/{$teamId}/members/{$captain->id}")
            ->assertStatus(400);

        // Captain removes member
        $this->withHeader('Authorization', "Bearer {$capToken}")
            ->deleteJson("/api/v1/teams/{$teamId}/members/{$member->id}")
            ->assertNoContent();
    }

    public function test_tournament_registration_validates_sport_and_prevents_duplicates(): void
    {
        $football = Sport::where('slug', 'football')->firstOrFail();
        $basketball = Sport::where('slug', 'basketball')->firstOrFail();
        [$organizer, $orgToken] = $this->makeUserWithRole('organizer', 'sa_org');
        [$cap1, $cap1Token] = $this->makeUserWithRole('player', 'sa_c1');
        [$cap2, $cap2Token] = $this->makeUserWithRole('player', 'sa_c2');

        $tId = $this->withHeader('Authorization', "Bearer {$orgToken}")
            ->postJson('/api/v1/tournaments', [
                'name' => 'Da Nang Cup '.uniqid(),
                'sport_id' => $football->id,
                'format' => 'round_robin',
                'max_teams' => 8,
            ])
            ->assertCreated()
            ->json('id');

        $fbTeam = Team::create([
            'name' => 'Football Squad '.uniqid(),
            'slug' => 'fb-'.uniqid(),
            'sport_id' => $football->id,
            'captain_id' => $cap1->id,
            'is_active' => true,
        ]);
        $bbTeam = Team::create([
            'name' => 'Hoops Squad '.uniqid(),
            'slug' => 'bb-'.uniqid(),
            'sport_id' => $basketball->id,
            'captain_id' => $cap2->id,
            'is_active' => true,
        ]);

        // Wrong sport rejected
        $this->withHeader('Authorization', "Bearer {$cap2Token}")
            ->postJson("/api/v1/tournaments/{$tId}/register", ['team_id' => $bbTeam->id])
            ->assertStatus(400);

        // Valid registration
        $this->withHeader('Authorization', "Bearer {$cap1Token}")
            ->postJson("/api/v1/tournaments/{$tId}/register", ['team_id' => $fbTeam->id])
            ->assertCreated()
            ->assertJsonPath('registration_status', 'pending');

        // Duplicate registration returns 409
        $this->withHeader('Authorization', "Bearer {$cap1Token}")
            ->postJson("/api/v1/tournaments/{$tId}/register", ['team_id' => $fbTeam->id])
            ->assertStatus(409);
    }

    public function test_organizer_approval_and_rejection_guard_non_organizer_and_notify_captains(): void
    {
        $football = Sport::where('slug', 'football')->firstOrFail();
        [$organizer, $orgToken] = $this->makeUserWithRole('organizer', 'sa_app_o');
        [$capA, $capAToken] = $this->makeUserWithRole('player', 'sa_app_ca');
        [$capB] = $this->makeUserWithRole('player', 'sa_app_cb');

        $tournament = Tournament::create([
            'name' => 'Approval Cup '.uniqid(),
            'slug' => 'app-cup-'.uniqid(),
            'sport_id' => $football->id,
            'organizer_id' => $organizer->id,
            'format' => 'round_robin',
            'status' => 'open',
            'min_teams' => 2,
            'entry_fee' => 0,
        ]);

        $teamA = Team::create(['name' => 'Team A '.uniqid(), 'slug' => 'ta-'.uniqid(), 'sport_id' => $football->id, 'captain_id' => $capA->id, 'is_active' => true]);
        $teamB = Team::create(['name' => 'Team B '.uniqid(), 'slug' => 'tb-'.uniqid(), 'sport_id' => $football->id, 'captain_id' => $capB->id, 'is_active' => true]);
        TournamentTeam::create(['tournament_id' => $tournament->id, 'team_id' => $teamA->id, 'status' => 'pending']);
        TournamentTeam::create(['tournament_id' => $tournament->id, 'team_id' => $teamB->id, 'status' => 'pending']);

        // Player cannot approve
        $this->withHeader('Authorization', "Bearer {$capAToken}")
            ->patchJson("/api/v1/tournaments/{$tournament->id}/registrations/{$teamA->id}", ['action' => 'approve'])
            ->assertForbidden();

        // Organizer approves A and rejects B
        $this->withHeader('Authorization', "Bearer {$orgToken}")
            ->patchJson("/api/v1/tournaments/{$tournament->id}/registrations/{$teamA->id}", ['action' => 'approve'])
            ->assertOk()
            ->assertJsonPath('registration_status', 'approved');

        $this->withHeader('Authorization', "Bearer {$orgToken}")
            ->patchJson("/api/v1/tournaments/{$tournament->id}/registrations/{$teamB->id}", [
                'action' => 'reject',
                'rejection_reason' => 'Roster incomplete',
            ])
            ->assertOk()
            ->assertJsonPath('registration_status', 'rejected');

        $this->assertTrue(Notification::where('user_id', $capA->id)->where('type', 'tournament_registration_approved')->exists());
        $this->assertTrue(Notification::where('user_id', $capB->id)->where('type', 'tournament_registration_rejected')->exists());
    }

    public function test_circle_method_schedule_generates_all_pairings_with_no_same_slot_team_or_court_clashes(): void
    {
        $football = Sport::where('slug', 'football')->firstOrFail();
        [$owner] = $this->makeUserWithRole('venue_owner', 'sa_sched_vo');
        [$organizer, $orgToken] = $this->makeUserWithRole('organizer', 'sa_sched_o');

        $venue = Venue::create([
            'owner_id' => $owner->id,
            'name' => 'Arena '.uniqid(),
            'address' => '1 Main St',
            'city' => 'Da Nang',
            'open_time' => '08:00:00',
            'close_time' => '22:00:00',
            'is_active' => true,
        ]);
        $court1 = Court::create(['venue_id' => $venue->id, 'sport_id' => $football->id, 'name' => 'C1', 'is_active' => true]);
        $court2 = Court::create(['venue_id' => $venue->id, 'sport_id' => $football->id, 'name' => 'C2', 'is_active' => true]);

        $tournament = Tournament::create([
            'name' => 'Round Robin 4 '.uniqid(),
            'slug' => 'rr4-'.uniqid(),
            'sport_id' => $football->id,
            'organizer_id' => $organizer->id,
            'format' => 'group_stage',
            'status' => 'open',
            'min_teams' => 2,
            'entry_fee' => 0,
        ]);

        $teamIds = [];
        for ($i = 1; $i <= 4; $i++) {
            [$cap] = $this->makeUserWithRole('player', "sa_t{$i}");
            $team = Team::create(['name' => "Club {$i} ".uniqid(), 'slug' => "c{$i}-".uniqid(), 'sport_id' => $football->id, 'captain_id' => $cap->id, 'is_active' => true]);
            TournamentTeam::create(['tournament_id' => $tournament->id, 'team_id' => $team->id, 'status' => 'approved']);
            $teamIds[] = $team->id;
        }

        $this->withHeader('Authorization', "Bearer {$orgToken}")
            ->postJson("/api/v1/tournaments/{$tournament->id}/groups", [
                'name' => 'Group A',
                'team_ids' => $teamIds,
            ])
            ->assertCreated();

        $start = Carbon::today()->addDays(2)->toDateString();
        $end = Carbon::today()->addDays(5)->toDateString();

        $schedRes = $this->withHeader('Authorization', "Bearer {$orgToken}")
            ->postJson("/api/v1/tournaments/{$tournament->id}/generate-schedule", [
                'court_ids' => [$court1->id, $court2->id],
                'start_date' => $start,
                'end_date' => $end,
                'daily_time_slots' => ['18:00', '19:30'],
            ]);

        // 4 teams => C(4,2) = 6 unique matches
        $schedRes->assertOk()
            ->assertJsonPath('matches_created', 6)
            ->assertJsonPath('conflicts_skipped', 0);

        $matches = TournamentMatch::where('tournament_id', $tournament->id)->get();
        $this->assertCount(6, $matches);

        $courtSlots = [];
        $teamSlots = [];
        $pairings = [];
        foreach ($matches as $m) {
            $d = $m->match_date->toDateString();
            $ts = substr((string) $m->time_slot, 0, 5);
            $cKey = "{$m->court_id}|{$d}|{$ts}";
            $this->assertArrayNotHasKey($cKey, $courtSlots, 'Court slot double-booked');
            $courtSlots[$cKey] = true;

            $hKey = "{$m->home_team_id}|{$d}|{$ts}";
            $aKey = "{$m->away_team_id}|{$d}|{$ts}";
            $this->assertArrayNotHasKey($hKey, $teamSlots, 'Home team plays twice at same slot');
            $this->assertArrayNotHasKey($aKey, $teamSlots, 'Away team plays twice at same slot');
            $teamSlots[$hKey] = true;
            $teamSlots[$aKey] = true;

            $pair = [$m->home_team_id, $m->away_team_id];
            sort($pair);
            $pairings["{$pair[0]}-{$pair[1]}"] = true;
        }
        $this->assertCount(6, $pairings);
    }

    public function test_circle_method_handles_odd_team_count_and_avoids_existing_court_conflicts(): void
    {
        $football = Sport::where('slug', 'football')->firstOrFail();
        [$owner] = $this->makeUserWithRole('venue_owner', 'sa_odd_vo');
        [$organizer, $orgToken] = $this->makeUserWithRole('organizer', 'sa_odd_o');

        $venue = Venue::create([
            'owner_id' => $owner->id,
            'name' => 'Odd Arena '.uniqid(),
            'address' => '2 Side St',
            'city' => 'Da Nang',
            'open_time' => '08:00:00',
            'close_time' => '22:00:00',
            'is_active' => true,
        ]);
        $court = Court::create(['venue_id' => $venue->id, 'sport_id' => $football->id, 'name' => 'Single Court', 'is_active' => true]);

        // Another tournament occupies 18:00 on day 1
        [$tOtherCap] = $this->makeUserWithRole('player', 'sa_other_c');
        $otherT = Tournament::create(['name' => 'Other '.uniqid(), 'slug' => 'other-'.uniqid(), 'sport_id' => $football->id, 'organizer_id' => $organizer->id, 'status' => 'ongoing']);
        $ot1 = Team::create(['name' => 'OT1 '.uniqid(), 'slug' => 'ot1-'.uniqid(), 'sport_id' => $football->id, 'captain_id' => $tOtherCap->id, 'is_active' => true]);
        $ot2 = Team::create(['name' => 'OT2 '.uniqid(), 'slug' => 'ot2-'.uniqid(), 'sport_id' => $football->id, 'captain_id' => $tOtherCap->id, 'is_active' => true]);
        $busyDate = Carbon::today()->addDays(3)->toDateString();
        TournamentMatch::create([
            'tournament_id' => $otherT->id,
            'home_team_id' => $ot1->id,
            'away_team_id' => $ot2->id,
            'court_id' => $court->id,
            'match_date' => $busyDate,
            'time_slot' => '18:00:00',
            'status' => 'scheduled',
        ]);

        // 3 teams => C(3,2) = 3 matches
        $tournament = Tournament::create([
            'name' => 'Triangular '.uniqid(),
            'slug' => 'tri-'.uniqid(),
            'sport_id' => $football->id,
            'organizer_id' => $organizer->id,
            'format' => 'round_robin',
            'status' => 'open',
        ]);
        for ($i = 1; $i <= 3; $i++) {
            [$cap] = $this->makeUserWithRole('player', "sa_tri_{$i}");
            $t = Team::create(['name' => "Tri {$i} ".uniqid(), 'slug' => "tri{$i}-".uniqid(), 'sport_id' => $football->id, 'captain_id' => $cap->id, 'is_active' => true]);
            TournamentTeam::create(['tournament_id' => $tournament->id, 'team_id' => $t->id, 'status' => 'approved']);
        }

        $res = $this->withHeader('Authorization', "Bearer {$orgToken}")
            ->postJson("/api/v1/tournaments/{$tournament->id}/generate-schedule", [
                'court_ids' => [$court->id],
                'start_date' => $busyDate,
                'end_date' => Carbon::today()->addDays(6)->toDateString(),
                'daily_time_slots' => ['18:00'],
            ]);

        $res->assertOk()
            ->assertJsonPath('matches_created', 3)
            ->assertJsonPath('conflicts_skipped', 0);

        $this->assertFalse(
            TournamentMatch::where('tournament_id', $tournament->id)
                ->where('court_id', $court->id)
                ->whereDate('match_date', $busyDate)
                ->where('time_slot', '18:00:00')
                ->exists()
        );
    }

    public function test_match_results_calculate_standings_sorting_and_top_scorers(): void
    {
        $football = Sport::where('slug', 'football')->firstOrFail();
        [$organizer, $orgToken] = $this->makeUserWithRole('organizer', 'sa_std_o');
        [$p1] = $this->makeUserWithRole('player', 'sa_std_p1');
        [$p2] = $this->makeUserWithRole('player', 'sa_std_p2');
        [$p3] = $this->makeUserWithRole('player', 'sa_std_p3');

        $t1 = Team::create(['name' => 'Alpha '.uniqid(), 'slug' => 'alpha-'.uniqid(), 'sport_id' => $football->id, 'captain_id' => $p1->id, 'is_active' => true]);
        $t2 = Team::create(['name' => 'Beta '.uniqid(), 'slug' => 'beta-'.uniqid(), 'sport_id' => $football->id, 'captain_id' => $p2->id, 'is_active' => true]);
        $t3 = Team::create(['name' => 'Gamma '.uniqid(), 'slug' => 'gamma-'.uniqid(), 'sport_id' => $football->id, 'captain_id' => $p3->id, 'is_active' => true]);
        TeamMember::create(['team_id' => $t1->id, 'user_id' => $p1->id, 'role' => 'captain']);
        TeamMember::create(['team_id' => $t2->id, 'user_id' => $p2->id, 'role' => 'captain']);
        TeamMember::create(['team_id' => $t3->id, 'user_id' => $p3->id, 'role' => 'captain']);

        $tournament = Tournament::create([
            'name' => 'Standings Cup '.uniqid(),
            'slug' => 'std-'.uniqid(),
            'sport_id' => $football->id,
            'organizer_id' => $organizer->id,
            'format' => 'group_stage',
            'status' => 'ongoing',
        ]);
        foreach ([$t1, $t2, $t3] as $tm) {
            TournamentTeam::create(['tournament_id' => $tournament->id, 'team_id' => $tm->id, 'status' => 'approved']);
        }

        $groupRes = $this->withHeader('Authorization', "Bearer {$orgToken}")
            ->postJson("/api/v1/tournaments/{$tournament->id}/groups", [
                'name' => 'Group A',
                'team_ids' => [$t1->id, $t2->id, $t3->id],
            ])->assertCreated();
        $groupId = $groupRes->json('id');

        $m1 = TournamentMatch::create(['tournament_id' => $tournament->id, 'group_id' => $groupId, 'home_team_id' => $t1->id, 'away_team_id' => $t2->id, 'status' => 'scheduled']);
        $m2 = TournamentMatch::create(['tournament_id' => $tournament->id, 'group_id' => $groupId, 'home_team_id' => $t2->id, 'away_team_id' => $t3->id, 'status' => 'scheduled']);

        // Alpha 3 - 0 Beta (p1 scores 2 goals)
        $this->withHeader('Authorization', "Bearer {$orgToken}")
            ->patchJson("/api/v1/tournaments/{$tournament->id}/matches/{$m1->id}/result", [
                'home_score' => 3,
                'away_score' => 0,
                'events' => [
                    ['player_id' => $p1->id, 'team_id' => $t1->id, 'event_type' => 'goal', 'minute' => 10],
                    ['player_id' => $p1->id, 'team_id' => $t1->id, 'event_type' => 'goal', 'minute' => 40],
                ],
            ])->assertOk();

        // Beta 1 - 1 Gamma (draw: Beta=1pt, Gamma=1pt)
        $this->withHeader('Authorization', "Bearer {$orgToken}")
            ->patchJson("/api/v1/tournaments/{$tournament->id}/matches/{$m2->id}/result", [
                'home_score' => 1,
                'away_score' => 1,
                'events' => [
                    ['player_id' => $p2->id, 'team_id' => $t2->id, 'event_type' => 'goal', 'minute' => 25],
                ],
            ])->assertOk();

        $standings = $this->withHeader('Authorization', "Bearer {$orgToken}")
            ->getJson("/api/v1/tournaments/{$tournament->id}/standings")
            ->assertOk()
            ->json();

        $this->assertCount(3, $standings);
        $this->assertSame($t1->id, $standings[0]['team_id']);
        $this->assertSame(3, $standings[0]['points']);
        $this->assertSame(3, $standings[0]['goal_difference']);

        // Gamma (GD 0) ranks ahead of Beta (GD -3) with 1 point each
        $this->assertSame($t3->id, $standings[1]['team_id']);
        $this->assertSame(1, $standings[1]['points']);
        $this->assertSame($t2->id, $standings[2]['team_id']);
        $this->assertSame(-3, $standings[2]['goal_difference']);

        $scorers = $this->withHeader('Authorization', "Bearer {$orgToken}")
            ->getJson("/api/v1/tournaments/{$tournament->id}/top-scorers")
            ->assertOk()
            ->json();

        $this->assertSame($p1->id, $scorers[0]['player_id']);
        $this->assertSame(2, $scorers[0]['goals']);
    }
}
