<?php

namespace Tests\Feature;

use App\Models\MatchPlayer;
use App\Models\Notification;
use App\Models\PickupMatch;
use App\Models\PickupRating;
use App\Models\PlayerProfile;
use App\Models\Sport;
use Illuminate\Support\Facades\DB;

class SportHubAndSmartMatchTest extends FeatureTestCase
{
    public function test_pickup_match_create_join_leave_and_host_leave_guard(): void
    {
        $football = Sport::where('slug', 'football')->firstOrFail();
        [$host, $hostToken] = $this->makeUserWithRole('player', 'sh_host');
        [$p2, $p2Token] = $this->makeUserWithRole('player', 'sh_p2');

        $matchRes = $this->withHeader('Authorization', "Bearer {$hostToken}")
            ->postJson('/api/v1/matches', [
                'sport_id' => $football->id,
                'title' => 'Evening 5v5',
                'area' => 'Hai Chau',
                'skill_level' => 'intermediate',
                'match_date' => now()->addDays(2)->toDateString(),
                'time_slot' => '18:30',
                'max_players' => 4,
            ])
            ->assertCreated()
            ->assertJsonPath('current_players', 1)
            ->assertJsonPath('status', 'open');

        $matchId = $matchRes->json('id');

        // Host cannot leave own match
        $this->withHeader('Authorization', "Bearer {$hostToken}")
            ->deleteJson("/api/v1/matches/{$matchId}/leave")
            ->assertStatus(400);

        // Player 2 joins -> duplicate join returns 409
        $this->withHeader('Authorization', "Bearer {$p2Token}")
            ->postJson("/api/v1/matches/{$matchId}/join")
            ->assertCreated();
        $this->withHeader('Authorization', "Bearer {$p2Token}")
            ->postJson("/api/v1/matches/{$matchId}/join")
            ->assertStatus(409);

        // Player 2 leaves
        $this->withHeader('Authorization', "Bearer {$p2Token}")
            ->deleteJson("/api/v1/matches/{$matchId}/leave")
            ->assertNoContent();

        $this->withHeader('Authorization', "Bearer {$hostToken}")
            ->getJson("/api/v1/matches/{$matchId}")
            ->assertOk()
            ->assertJsonPath('current_players', 1);
    }

    public function test_match_capacity_transitions_to_full_blocks_extra_join_and_reopens_on_leave(): void
    {
        $football = Sport::where('slug', 'football')->firstOrFail();
        [, $hostToken] = $this->makeUserWithRole('player', 'sh_cap_h');
        [, $p2Token] = $this->makeUserWithRole('player', 'sh_cap_2');
        [, $p3Token] = $this->makeUserWithRole('player', 'sh_cap_3');

        $matchId = $this->withHeader('Authorization', "Bearer {$hostToken}")
            ->postJson('/api/v1/matches', [
                'sport_id' => $football->id,
                'title' => '1v1 Challenge',
                'area' => 'Son Tra',
                'skill_level' => 'advanced',
                'match_date' => now()->addDays(3)->toDateString(),
                'time_slot' => '17:00',
                'max_players' => 2,
            ])
            ->assertCreated()
            ->json('id');

        // 2nd player fills capacity -> status becomes full
        $this->withHeader('Authorization', "Bearer {$p2Token}")
            ->postJson("/api/v1/matches/{$matchId}/join")
            ->assertCreated();

        $this->withHeader('Authorization', "Bearer {$hostToken}")
            ->getJson("/api/v1/matches/{$matchId}")
            ->assertOk()
            ->assertJsonPath('status', 'full')
            ->assertJsonPath('current_players', 2);

        // 3rd player rejected because match is full
        $this->withHeader('Authorization', "Bearer {$p3Token}")
            ->postJson("/api/v1/matches/{$matchId}/join")
            ->assertStatus(400);

        // Leaving reopens match to open so 3rd player can join
        $this->withHeader('Authorization', "Bearer {$p2Token}")
            ->deleteJson("/api/v1/matches/{$matchId}/leave")
            ->assertNoContent();

        $this->withHeader('Authorization', "Bearer {$hostToken}")
            ->getJson("/api/v1/matches/{$matchId}")
            ->assertOk()
            ->assertJsonPath('status', 'open');

        $this->withHeader('Authorization', "Bearer {$p3Token}")
            ->postJson("/api/v1/matches/{$matchId}/join")
            ->assertCreated();
    }

    public function test_joining_pickup_match_creates_host_notification_and_adds_player_to_chat_room(): void
    {
        $football = Sport::where('slug', 'football')->firstOrFail();
        [$host, $hostToken] = $this->makeUserWithRole('player', 'sh_noti_h');
        [$guest, $guestToken] = $this->makeUserWithRole('player', 'sh_noti_g');

        $match = $this->withHeader('Authorization', "Bearer {$hostToken}")
            ->postJson('/api/v1/matches', [
                'sport_id' => $football->id,
                'title' => 'Chat & Noti Match',
                'area' => 'Da Nang',
                'skill_level' => 'intermediate',
                'match_date' => now()->addDays(2)->toDateString(),
                'time_slot' => '19:00',
                'max_players' => 6,
            ])
            ->assertCreated()
            ->json();

        $this->withHeader('Authorization', "Bearer {$guestToken}")
            ->postJson("/api/v1/matches/{$match['id']}/join")
            ->assertCreated();

        $this->assertTrue(
            Notification::where('user_id', $host->id)
                ->where('type', 'match_joined')
                ->exists()
        );

        $this->assertTrue(
            DB::table('chat_room_members')
                ->where('room_id', $match['chat_room_id'])
                ->where('user_id', $guest->id)
                ->exists()
        );
    }

    public function test_smart_match_v2_scores_and_prioritizes_co_play_and_rating_history(): void
    {
        $football = Sport::where('slug', 'football')->firstOrFail();
        [$host, $hostToken] = $this->makeUserWithRole('player', 'sm_host');
        [$buddy] = $this->makeUserWithRole('player', 'sm_buddy');
        [$stranger] = $this->makeUserWithRole('player', 'sm_stranger');

        foreach ([$buddy, $stranger] as $cand) {
            PlayerProfile::create([
                'user_id' => $cand->id,
                'sport_id' => $football->id,
                'skill_level' => 'intermediate',
                'city' => 'Da Nang',
                'is_visible' => true,
            ]);
        }

        for ($i = 1; $i <= 2; $i++) {
            $past = PickupMatch::create([
                'host_id' => $host->id,
                'sport_id' => $football->id,
                'title' => "Past Game {$i}",
                'area' => 'Da Nang',
                'match_date' => now()->subDays($i * 5)->toDateString(),
                'time_slot' => '18:00',
                'max_players' => 10,
                'skill_level' => 'intermediate',
                'status' => 'completed',
            ]);
            MatchPlayer::create(['match_id' => $past->id, 'user_id' => $buddy->id, 'status' => 'joined', 'attended' => true]);
            PickupRating::create([
                'match_id' => $past->id,
                'rater_id' => $host->id,
                'rated_user_id' => $buddy->id,
                'skill_score' => 5,
                'punctuality_score' => 5,
            ]);
        }

        $target = PickupMatch::create([
            'host_id' => $host->id,
            'sport_id' => $football->id,
            'title' => 'Smart Match Target',
            'area' => 'Da Nang',
            'match_date' => now()->addDays(2)->toDateString(),
            'time_slot' => '18:00',
            'max_players' => 10,
            'skill_level' => 'intermediate',
            'status' => 'open',
        ]);

        $res = $this->withHeader('Authorization', "Bearer {$hostToken}")
            ->postJson('/api/v1/ai/smart-match', ['match_id' => $target->id, 'top_n' => 5])
            ->assertOk()
            ->assertJsonPath('version', 'v2')
            ->assertJsonPath('recommendations.0.user_id', $buddy->id)
            ->assertJsonPath('recommendations.0.co_play_count', 2);

        $this->assertGreaterThan(
            $res->json('recommendations.1.suitability_pct'),
            $res->json('recommendations.0.suitability_pct'),
        );
    }

    public function test_smart_match_precision_at_3_evaluation_shows_v2_improvement_over_v1(): void
    {
        [, $token] = $this->makeUserWithRole('player', 'sm_eval');

        $res = $this->withHeader('Authorization', "Bearer {$token}")
            ->getJson('/api/v1/ai/smart-match/evaluate')
            ->assertOk()
            ->assertJsonPath('k', 3)
            ->assertJsonPath('version', 'v2');

        $table = collect($res->json('metrics_table'))->keyBy('metric');
        $this->assertTrue($table->has('Precision@3'));
        $this->assertTrue($table->has('Recall@3'));
        $this->assertTrue($table->has('NDCG@3'));

        $p3 = $table->get('Precision@3');
        $this->assertGreaterThan($p3['v1'], $p3['v2']);
        $this->assertGreaterThanOrEqual(0.0, $p3['v2']);
        $this->assertLessThanOrEqual(1.0, $p3['v2']);
    }
}
