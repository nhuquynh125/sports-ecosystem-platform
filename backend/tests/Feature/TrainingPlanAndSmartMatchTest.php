<?php

namespace Tests\Feature;

use App\Models\MatchPlayer;
use App\Models\PickupMatch;
use App\Models\PickupRating;
use App\Models\PlayerProfile;
use App\Models\Sport;
use App\Models\User;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use PHPOpenSourceSaver\JWTAuth\Facades\JWTAuth;
use Tests\TestCase;

class TrainingPlanAndSmartMatchTest extends TestCase
{
    use DatabaseTransactions;

    public function createApplication()
    {
        $app = parent::createApplication();
        if (! extension_loaded('pdo_sqlite')) {
            $app['config']->set('database.default', 'mysql');
            $app['config']->set('database.connections.mysql.database', 'sports_ecosystem');
        }
        return $app;
    }

    protected function setUp(): void
    {
        parent::setUp();

        if (extension_loaded('pdo_sqlite') && config('database.default') === 'sqlite') {
            $this->createMinimalSchema();
        }
    }

    public function test_training_plan_generate_list_and_toggle_updates_linked_goal(): void
    {
        $suffix = uniqid();
        $sport = Sport::firstOrCreate(
            ['slug' => 'running'],
            ['name' => 'Running', 'is_active' => true],
        );
        $user = User::create([
            'email'         => "runner_{$suffix}@example.com",
            'username'      => "runner_{$suffix}",
            'password_hash' => Hash::make('Password123!'),
            'full_name'     => 'Runner One',
            'is_active'     => true,
        ]);
        $token = JWTAuth::fromUser($user);

        $genRes = $this->withHeader('Authorization', "Bearer {$token}")
            ->postJson('/api/v1/sportiq/training-plans/generate', [
                'sport_id'         => $sport->id,
                'goal_description' => '5km 35 phút → 28 phút',
                'total_weeks'      => 4,
            ]);

        $genRes->assertCreated()
            ->assertJsonPath('total_weeks', 4)
            ->assertJsonPath('goal_description', '5km 35 phút → 28 phút')
            ->assertJsonPath('status', 'active');

        $plan = $genRes->json();
        $this->assertNotEmpty($plan['ai_explanation']);
        $this->assertCount(28, $plan['details']); // 4 weeks * 7 days
        $this->assertNotNull($plan['goal_id']);

        // List endpoint
        $listRes = $this->withHeader('Authorization', "Bearer {$token}")
            ->getJson('/api/v1/sportiq/training-plans');

        $listRes->assertOk()
            ->assertJsonPath('total', 1)
            ->assertJsonPath('items.0.id', $plan['id']);

        // Find first non-rest workout and toggle it complete
        $workoutDetail = collect($plan['details'])->first(fn ($d) => $d['session_type'] !== 'rest');
        $this->assertNotNull($workoutDetail);

        $toggleRes = $this->withHeader('Authorization', "Bearer {$token}")
            ->patchJson("/api/v1/sportiq/training-plan-details/{$workoutDetail['id']}/toggle");

        $toggleRes->assertOk()
            ->assertJsonPath('detail.is_completed', true)
            ->assertJsonPath('plan.completed_sessions', 1);

        $this->assertNotNull($toggleRes->json('detail.workout_id'));
        $this->assertNotEmpty($toggleRes->json('updated_goals'));

        // Untoggle back to incomplete removes linked workout
        $untoggleRes = $this->withHeader('Authorization', "Bearer {$token}")
            ->patchJson("/api/v1/sportiq/training-plan-details/{$workoutDetail['id']}/toggle");

        $untoggleRes->assertOk()
            ->assertJsonPath('detail.is_completed', false)
            ->assertJsonPath('detail.workout_id', null)
            ->assertJsonPath('plan.completed_sessions', 0);

        // Another user cannot toggle someone else's plan detail
        $other = User::create([
            'email'         => "other_{$suffix}@example.com",
            'username'      => "other_{$suffix}",
            'password_hash' => Hash::make('Password123!'),
            'full_name'     => 'Other User',
            'is_active'     => true,
        ]);
        $otherToken = JWTAuth::fromUser($other);
        $this->withHeader('Authorization', "Bearer {$otherToken}")
            ->patchJson("/api/v1/sportiq/training-plan-details/{$workoutDetail['id']}/toggle")
            ->assertNotFound();
    }

    public function test_smart_match_v2_uses_co_play_history_and_evaluate_returns_metrics(): void
    {
        $suffix = uniqid();
        $sport = Sport::firstOrCreate(
            ['slug' => 'football'],
            ['name' => 'Football', 'is_active' => true],
        );

        $host = User::create([
            'email'         => "host_{$suffix}@example.com",
            'username'      => "host_{$suffix}",
            'password_hash' => Hash::make('Password123!'),
            'full_name'     => 'Match Host',
            'is_active'     => true,
        ]);
        $coPlayer = User::create([
            'email'         => "buddy_{$suffix}@example.com",
            'username'      => "buddy_{$suffix}",
            'password_hash' => Hash::make('Password123!'),
            'full_name'     => 'Trusted Buddy',
            'is_active'     => true,
        ]);
        $stranger = User::create([
            'email'         => "stranger_{$suffix}@example.com",
            'username'      => "stranger_{$suffix}",
            'password_hash' => Hash::make('Password123!'),
            'full_name'     => 'New Player',
            'is_active'     => true,
        ]);

        foreach ([$coPlayer, $stranger] as $cand) {
            PlayerProfile::create([
                'user_id'     => $cand->id,
                'sport_id'    => $sport->id,
                'skill_level' => 'intermediate',
                'city'        => 'Da Nang',
                'is_visible'  => true,
            ]);
        }

        // Past completed matches where host & buddy co-played and host rated buddy 5/5
        for ($i = 1; $i <= 3; $i++) {
            $past = PickupMatch::create([
                'host_id'     => $host->id,
                'sport_id'    => $sport->id,
                'title'       => "Past Match {$i}",
                'area'        => 'Da Nang',
                'match_date'  => now()->subDays($i * 7)->toDateString(),
                'time_slot'   => '18:00',
                'max_players' => 10,
                'skill_level' => 'intermediate',
                'status'      => 'completed',
            ]);
            MatchPlayer::create(['match_id' => $past->id, 'user_id' => $coPlayer->id, 'status' => 'joined', 'attended' => true]);
            PickupRating::create([
                'match_id'          => $past->id,
                'rater_id'          => $host->id,
                'rated_user_id'     => $coPlayer->id,
                'skill_score'       => 5,
                'punctuality_score' => 5,
            ]);
        }

        $targetMatch = PickupMatch::create([
            'host_id'     => $host->id,
            'sport_id'    => $sport->id,
            'title'       => 'Friday Evening 7v7',
            'area'        => 'Da Nang',
            'match_date'  => now()->addDays(2)->toDateString(),
            'time_slot'   => '18:00',
            'max_players' => 14,
            'skill_level' => 'intermediate',
            'status'      => 'open',
        ]);

        $token = JWTAuth::fromUser($host);

        $recRes = $this->withHeader('Authorization', "Bearer {$token}")
            ->postJson('/api/v1/ai/smart-match', ['match_id' => $targetMatch->id, 'top_n' => 5]);

        $recRes->assertOk()
            ->assertJsonPath('version', 'v2')
            ->assertJsonPath('recommendations.0.user_id', $coPlayer->id)
            ->assertJsonPath('recommendations.0.co_play_count', 3);

        $this->assertGreaterThan(
            $recRes->json('recommendations.1.feature_breakdown.co_play_history'),
            $recRes->json('recommendations.0.feature_breakdown.co_play_history'),
        );

        $evalRes = $this->withHeader('Authorization', "Bearer {$token}")
            ->getJson('/api/v1/ai/smart-match/evaluate');

        $evalRes->assertOk()
            ->assertJsonPath('k', 3)
            ->assertJsonPath('metrics_table.0.metric', 'Precision@3')
            ->assertJsonPath('metrics_table.1.metric', 'Recall@3')
            ->assertJsonPath('metrics_table.2.metric', 'NDCG@3');
    }

    private function createMinimalSchema(): void
    {
        Schema::dropAllTables();

        Schema::create('roles', function (Blueprint $table) {
            $table->increments('id');
            $table->string('name', 30)->unique();
            $table->string('description')->nullable();
        });
        Schema::create('users', function (Blueprint $table) {
            $table->id();
            $table->string('email')->unique();
            $table->string('username')->unique();
            $table->string('password_hash');
            $table->string('full_name');
            $table->string('phone')->nullable();
            $table->string('avatar_url')->nullable();
            $table->date('date_of_birth')->nullable();
            $table->boolean('is_active')->default(true);
            $table->boolean('allow_scouting')->default(false);
            $table->timestamp('last_login_at')->nullable();
            $table->timestamps();
        });
        Schema::create('user_roles', function (Blueprint $table) {
            $table->unsignedBigInteger('user_id');
            $table->unsignedInteger('role_id');
            $table->timestamp('assigned_at')->nullable();
            $table->unsignedBigInteger('assigned_by')->nullable();
        });
        Schema::create('sports', function (Blueprint $table) {
            $table->increments('id');
            $table->string('name')->unique();
            $table->string('slug')->unique();
            $table->string('icon_url')->nullable();
            $table->string('description')->nullable();
            $table->boolean('is_active')->default(true);
            $table->timestamps();
        });
        Schema::create('player_profiles', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('user_id')->unique();
            $table->unsignedInteger('sport_id');
            $table->string('skill_level')->default('beginner');
            $table->string('position')->nullable();
            $table->string('city')->nullable();
            $table->string('bio')->nullable();
            $table->boolean('is_visible')->default(true);
            $table->timestamps();
        });
        Schema::create('player_availability', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('player_profile_id');
            $table->unsignedTinyInteger('day_of_week');
            $table->time('start_time');
            $table->time('end_time');
            $table->timestamps();
        });
        Schema::create('pickup_matches', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('host_id');
            $table->unsignedInteger('sport_id');
            $table->string('title');
            $table->text('description')->nullable();
            $table->string('area')->nullable();
            $table->string('location_detail')->nullable();
            $table->decimal('latitude', 9, 6)->nullable();
            $table->decimal('longitude', 9, 6)->nullable();
            $table->date('match_date');
            $table->time('time_slot');
            $table->integer('duration_minutes')->default(90);
            $table->integer('max_players')->default(10);
            $table->string('skill_level')->default('intermediate');
            $table->string('status')->default('open');
            $table->unsignedBigInteger('chat_room_id')->nullable();
            $table->timestamps();
        });
        Schema::create('match_players', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('match_id');
            $table->unsignedBigInteger('user_id');
            $table->string('status')->default('joined');
            $table->boolean('attended')->default(false);
            $table->timestamp('joined_at')->nullable();
        });
        Schema::create('pickup_ratings', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('match_id');
            $table->unsignedBigInteger('rater_id');
            $table->unsignedBigInteger('rated_user_id');
            $table->unsignedTinyInteger('skill_score');
            $table->unsignedTinyInteger('punctuality_score');
            $table->text('comment')->nullable();
            $table->timestamp('created_at')->nullable();
        });
        Schema::create('performance_metrics', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('user_id');
            $table->unsignedInteger('sport_id')->nullable();
            $table->unsignedInteger('matches_played')->default(0);
            $table->unsignedInteger('wins')->default(0);
            $table->unsignedInteger('goals_or_points')->default(0);
            $table->float('avg_pace_min_per_km')->nullable();
            $table->float('weekly_distance_km')->default(0);
            $table->integer('elo_rating')->default(1000);
            $table->timestamp('updated_at')->nullable();
        });
        Schema::create('workouts', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('user_id');
            $table->unsignedInteger('sport_id');
            $table->date('workout_date');
            $table->string('workout_type');
            $table->integer('duration_minutes');
            $table->float('distance_km')->nullable();
            $table->integer('calories')->nullable();
            $table->integer('avg_heart_rate')->nullable();
            $table->text('notes')->nullable();
            $table->timestamps();
        });
        Schema::create('goals', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('user_id');
            $table->unsignedInteger('sport_id');
            $table->string('title');
            $table->string('target_metric');
            $table->float('current_value')->default(0);
            $table->float('target_value');
            $table->date('deadline');
            $table->string('status')->default('active');
            $table->timestamps();
        });
        Schema::create('training_plans', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('user_id');
            $table->unsignedInteger('sport_id');
            $table->unsignedBigInteger('goal_id')->nullable();
            $table->string('goal_description');
            $table->date('start_date');
            $table->date('end_date');
            $table->unsignedTinyInteger('total_weeks');
            $table->text('ai_explanation');
            $table->string('status')->default('active');
            $table->timestamps();
        });
        Schema::create('training_plan_details', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('training_plan_id');
            $table->unsignedTinyInteger('week_number');
            $table->unsignedTinyInteger('day_of_week');
            $table->string('session_type');
            $table->float('target_distance_km')->nullable();
            $table->integer('target_duration_min')->default(0);
            $table->float('target_pace')->nullable();
            $table->text('instructions')->nullable();
            $table->boolean('is_completed')->default(false);
            $table->timestamp('completed_at')->nullable();
            $table->unsignedBigInteger('workout_id')->nullable();
            $table->timestamps();
        });
    }
}
