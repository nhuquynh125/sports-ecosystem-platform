<?php

namespace Tests\Feature;

use App\Models\AthleteProfile;
use App\Models\Club;
use App\Models\ClubPlayer;
use App\Models\Sport;
use App\Support\Formations;

class SportScoutAndFootballManagerTest extends FeatureTestCase
{
    public function test_sportscout_evaluate_computes_percentiles_and_knn_recommendations(): void
    {
        $this->ensureScoutReferenceData();
        $football = Sport::where('slug', 'football')->firstOrFail();
        [$player, $playerToken] = $this->makeUserWithRole('player', 'sc_eval_p');

        $evalRes = $this->withHeader('Authorization', "Bearer {$playerToken}")
            ->postJson('/api/v1/scout/evaluate', [
                'age' => 20,
                'gender' => 'male',
                'height_cm' => 176,
                'weight_kg' => 68,
                'sprint_100m_sec' => 11.4,
                'run_5km_min' => 20.5,
                'vertical_jump_cm' => 58,
                'agility_sec' => 10.1,
                'endurance_level' => 9,
                'sport_id' => $football->id,
            ]);

        $evalRes->assertCreated()
            ->assertJsonPath('percentile_breakdown.benchmark_sport.id', $football->id)
            ->assertJsonCount(3, 'recommended_sports');

        $score = (float) $evalRes->json('overall_score');
        $this->assertGreaterThan(70.0, $score);
        $this->assertLessThanOrEqual(100.0, $score);
        $this->assertNotEmpty($evalRes->json('strengths'));
    }

    public function test_sportscout_enforces_opt_out_privacy_rbac_and_coach_watchlist(): void
    {
        $this->ensureScoutReferenceData();
        [$optedOutUser] = $this->makeUserWithRole('player', 'sc_opt_out', allowScouting: false);
        [$openUser] = $this->makeUserWithRole('player', 'sc_open', allowScouting: true);
        [, $playerToken] = $this->makeUserWithRole('player', 'sc_not_coach');
        [, $coachToken] = $this->makeUserWithRole('coach', 'sc_coach');

        $optOutProfile = AthleteProfile::create([
            'user_id' => $optedOutUser->id,
            'age' => 22,
            'sprint_100m_sec' => 12.2,
            'run_5km_min' => 23.0,
            'vertical_jump_cm' => 50,
            'endurance_level' => 7,
        ]);
        $openProfile = AthleteProfile::create([
            'user_id' => $openUser->id,
            'age' => 21,
            'sprint_100m_sec' => 11.9,
            'run_5km_min' => 22.0,
            'vertical_jump_cm' => 52,
            'endurance_level' => 8,
        ]);

        // Coach cannot evaluate opted-out athlete
        $this->withHeader('Authorization', "Bearer {$coachToken}")
            ->postJson('/api/v1/scout/evaluate', ['athlete_profile_id' => $optOutProfile->id])
            ->assertForbidden();

        // Player cannot access coach watchlist
        $this->withHeader('Authorization', "Bearer {$playerToken}")
            ->getJson('/api/v1/scout/watchlist')
            ->assertForbidden();

        // Coach adds open athlete to watchlist, avoids duplicate (409), and removes
        $this->withHeader('Authorization', "Bearer {$coachToken}")
            ->postJson('/api/v1/scout/watchlist', [
                'athlete_profile_id' => $openProfile->id,
                'notes' => 'Promising speed',
            ])
            ->assertCreated()
            ->assertJsonPath('notes', 'Promising speed');

        $this->withHeader('Authorization', "Bearer {$coachToken}")
            ->postJson('/api/v1/scout/watchlist', ['athlete_profile_id' => $openProfile->id])
            ->assertStatus(409);

        $this->withHeader('Authorization', "Bearer {$coachToken}")
            ->deleteJson("/api/v1/scout/watchlist/{$openProfile->id}")
            ->assertNoContent();
    }

    public function test_fm_club_squad_and_lineup_save_validate_ownership_and_eleven_slots(): void
    {
        [$manager, $mgrToken] = $this->makeUserWithRole('player', 'fm_mgr');
        [, $otherToken] = $this->makeUserWithRole('player', 'fm_other');

        $clubId = $this->withHeader('Authorization', "Bearer {$mgrToken}")
            ->postJson('/api/v1/fm/clubs', [
                'name' => 'Hoi An FC',
                'short_name' => 'HAF',
                'formation' => '4-3-3',
                'tactical_style' => 'pressing',
            ])
            ->assertCreated()
            ->assertJsonPath('data.short_name', 'HAF')
            ->json('data.id');

        // Other user cannot add players
        $this->withHeader('Authorization', "Bearer {$otherToken}")
            ->postJson("/api/v1/fm/clubs/{$clubId}/players", [
                'name' => 'Intruder', 'jersey_number' => 9, 'position' => 'ST',
                'pace' => 70, 'shooting' => 70, 'passing' => 70, 'defending' => 50, 'physical' => 70,
            ])
            ->assertForbidden();

        $positions = ['GK', 'LB', 'CB', 'CB', 'RB', 'CDM', 'CM', 'CM', 'LW', 'ST', 'RW'];
        $slots = [];
        foreach ($positions as $idx => $pos) {
            $pid = $this->withHeader('Authorization', "Bearer {$mgrToken}")
                ->postJson("/api/v1/fm/clubs/{$clubId}/players", [
                    'name' => "Player {$idx}",
                    'jersey_number' => $idx + 1,
                    'position' => $pos,
                    'pace' => 75,
                    'shooting' => 72,
                    'passing' => 74,
                    'defending' => 70,
                    'physical' => 73,
                ])
                ->assertCreated()
                ->json('data.id');
            $slots[(string) $idx] = $pid;
        }

        // Duplicate jersey number rejected
        $this->withHeader('Authorization', "Bearer {$mgrToken}")
            ->postJson("/api/v1/fm/clubs/{$clubId}/players", [
                'name' => 'Dup', 'jersey_number' => 1, 'position' => 'GK',
                'pace' => 60, 'shooting' => 60, 'passing' => 60, 'defending' => 60, 'physical' => 60,
            ])
            ->assertStatus(422);

        // Save lineup sets it active and updates club formation
        $this->withHeader('Authorization', "Bearer {$mgrToken}")
            ->postJson("/api/v1/fm/clubs/{$clubId}/lineups", [
                'name' => 'Cup Final XI',
                'formation' => '4-4-2',
                'slots' => $slots,
                'is_active' => true,
            ])
            ->assertCreated()
            ->assertJsonPath('data.formation', '4-4-2')
            ->assertJsonPath('data.is_active', true);

        $this->assertSame('4-4-2', Club::findOrFail($clubId)->formation);
    }

    public function test_fm_ai_tactical_analysis_and_poisson_match_simulation(): void
    {
        [$user, $token] = $this->makeUserWithRole('player', 'fm_sim');

        $makeClub = function (string $name, string $short, string $formation, int $rating) use ($user): Club {
            $club = Club::create([
                'owner_id' => $user->id,
                'name' => $name,
                'short_name' => $short,
                'formation' => $formation,
                'tactical_style' => 'balanced',
            ]);
            foreach (Formations::SLOTS[$formation] as $idx => $pos) {
                ClubPlayer::create([
                    'club_id' => $club->id,
                    'name' => "{$short} #{$idx}",
                    'jersey_number' => $idx + 1,
                    'position' => $pos,
                    'pace' => $rating,
                    'shooting' => $rating,
                    'passing' => $rating,
                    'defending' => $rating,
                    'physical' => $rating,
                ]);
            }
            $club->lineups()->create([
                'name' => 'Starting XI',
                'formation' => $formation,
                'slots' => Formations::autoFill($club->players()->get(), $formation),
                'is_active' => true,
            ]);

            return $club;
        };

        $strong = $makeClub('Saigon Titans', 'SGT', '4-3-3', 84);
        $weak = $makeClub('Hue Rookies', 'HUR', '4-4-2', 60);

        // AI tactical analyze endpoint
        $this->withHeader('Authorization', "Bearer {$token}")
            ->postJson("/api/v1/fm/clubs/{$strong->id}/analyze", ['opponent_formation' => '4-4-2'])
            ->assertOk()
            ->assertJsonPath('data.counter_formation.recommended_formation', '4-3-3')
            ->assertJsonPath('data.starters_count', 11);

        // Poisson simulation endpoint
        $sim = $this->withHeader('Authorization', "Bearer {$token}")
            ->postJson('/api/v1/fm/simulate', [
                'home_club_id' => $strong->id,
                'away_club_id' => $weak->id,
                'iterations' => 1000,
            ])
            ->assertOk()
            ->assertJsonPath('data.probabilities.iterations', 1000)
            ->json('data');

        $this->assertGreaterThan($sim['expected_goals']['away'], $sim['expected_goals']['home']);
        $this->assertGreaterThan($sim['probabilities']['away_win'], $sim['probabilities']['home_win']);
        $this->assertEqualsWithDelta(
            100.0,
            $sim['probabilities']['home_win'] + $sim['probabilities']['draw'] + $sim['probabilities']['away_win'],
            0.2,
        );
    }
}
