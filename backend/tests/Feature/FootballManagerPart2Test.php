<?php

namespace Tests\Feature;

use App\Models\Club;
use App\Models\ClubPlayer;
use App\Models\User;
use App\Support\Formations;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use PHPOpenSourceSaver\JWTAuth\Facades\JWTAuth;
use Tests\TestCase;

class FootballManagerPart2Test extends TestCase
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
            $this->createMinimalFmSchema();
        }
    }

    public function test_fm_part2_endpoints_require_authentication(): void
    {
        $this->postJson('/api/v1/fm/clubs/1/analyze')->assertUnauthorized();
        $this->postJson('/api/v1/fm/clubs/1/ask', ['question' => 'Where is my lineup weak?'])->assertUnauthorized();
        $this->postJson('/api/v1/fm/simulate', ['home_club_id' => 1, 'away_club_id' => 2])->assertUnauthorized();
    }

    public function test_analyze_and_ask_endpoints_return_expected_payloads(): void
    {
        $user = $this->makeUser('fm_api_user');
        $token = JWTAuth::fromUser($user);

        $club = $this->seedClubWithSquad($user, 'Hue Lions', 'HUE', '4-3-3', 76);

        // Set one starter below 65 to verify weak_positions detection via HTTP
        $club->players()->where('position', 'RW')->firstOrFail()->update([
            'pace' => 58, 'shooting' => 58, 'passing' => 58, 'defending' => 58, 'physical' => 58,
        ]);

        $analyzeRes = $this->withHeader('Authorization', "Bearer {$token}")
            ->postJson("/api/v1/fm/clubs/{$club->id}/analyze", [
                'opponent_formation' => '3-5-2',
            ]);

        $analyzeRes->assertOk()
            ->assertJsonPath('data.club_id', $club->id)
            ->assertJsonPath('data.formation', '4-3-3')
            ->assertJsonPath('data.line_ratings.attack.code', 'ATK')
            ->assertJsonPath('data.line_ratings.midfield.code', 'MID')
            ->assertJsonPath('data.line_ratings.defense.code', 'DEF')
            ->assertJsonPath('data.line_ratings.goalkeeper.code', 'GK')
            ->assertJsonPath('data.counter_formation.opponent_formation', '3-5-2')
            ->assertJsonPath('data.counter_formation.recommended_formation', '4-3-3');

        $this->assertNotEmpty($analyzeRes->json('data.weak_positions'));
        $this->assertNotEmpty($analyzeRes->json('data.bench_gaps.missing_positions'));

        // Validation failure for unsupported opponent formation
        $this->withHeader('Authorization', "Bearer {$token}")
            ->postJson("/api/v1/fm/clubs/{$club->id}/analyze", ['opponent_formation' => '5-3-2'])
            ->assertStatus(422);

        // Ask endpoint (Vietnamese)
        $askRes = $this->withHeader('Authorization', "Bearer {$token}")
            ->postJson("/api/v1/fm/clubs/{$club->id}/ask", [
                'question' => 'Đội hình yếu ở đâu?',
            ]);

        $askRes->assertOk()
            ->assertJsonPath('data.club_id', $club->id)
            ->assertJsonPath('data.language', 'vi')
            ->assertJsonPath('data.source', 'rule_engine');

        $this->assertStringContainsString('58', $askRes->json('data.answer'));

        // Ask validation error on empty question
        $this->withHeader('Authorization', "Bearer {$token}")
            ->postJson("/api/v1/fm/clubs/{$club->id}/ask", ['question' => ''])
            ->assertStatus(422);
    }

    public function test_simulate_endpoint_returns_poisson_probabilities_and_rejects_same_club(): void
    {
        $user = $this->makeUser('fm_sim_user');
        $token = JWTAuth::fromUser($user);

        $home = $this->seedClubWithSquad($user, 'Danang FC', 'DNF', '4-3-3', 82);
        $away = $this->seedClubWithSquad($user, 'Cantho FC', 'CTF', '4-4-2', 64);

        $simRes = $this->withHeader('Authorization', "Bearer {$token}")
            ->postJson('/api/v1/fm/simulate', [
                'home_club_id' => $home->id,
                'away_club_id' => $away->id,
            ]);

        $simRes->assertOk()
            ->assertJsonPath('data.home_club.id', $home->id)
            ->assertJsonPath('data.away_club.id', $away->id)
            ->assertJsonPath('data.probabilities.iterations', 1000);

        $data = $simRes->json('data');
        $this->assertGreaterThan($data['expected_goals']['away'], $data['expected_goals']['home']);
        $this->assertGreaterThan($data['probabilities']['away_win'], $data['probabilities']['home_win']);
        $this->assertIsInt($data['simulated_match']['home_goals']);
        $this->assertIsInt($data['simulated_match']['away_goals']);
        $this->assertNotEmpty($data['simulated_match']['events']);

        // Same club must return 422
        $this->withHeader('Authorization', "Bearer {$token}")
            ->postJson('/api/v1/fm/simulate', [
                'home_club_id' => $home->id,
                'away_club_id' => $home->id,
            ])
            ->assertStatus(422);
    }

    private function makeUser(string $prefix): User
    {
        $suffix = uniqid();

        return User::create([
            'email' => "{$prefix}_{$suffix}@example.com",
            'username' => "{$prefix}_{$suffix}",
            'password_hash' => Hash::make('Password123!'),
            'full_name' => "Manager {$prefix}",
            'is_active' => true,
        ]);
    }

    private function seedClubWithSquad(User $owner, string $name, string $short, string $formation, int $stat): Club
    {
        $club = Club::create([
            'owner_id' => $owner->id,
            'name' => $name,
            'short_name' => $short,
            'formation' => $formation,
            'tactical_style' => 'balanced',
        ]);

        // 12 players -> leaves several positions with 0 bench subs
        $positions = ['GK', 'LB', 'CB', 'CB', 'RB', 'CDM', 'CM', 'CM', 'LW', 'ST', 'RW', 'ST'];
        foreach ($positions as $idx => $pos) {
            ClubPlayer::create([
                'club_id' => $club->id,
                'name' => "{$short} Player {$idx}",
                'jersey_number' => $idx + 1,
                'position' => $pos,
                'pace' => $stat,
                'shooting' => $stat,
                'passing' => $stat,
                'defending' => $stat,
                'physical' => $stat,
            ]);
        }

        $club->lineups()->create([
            'name' => 'Matchday XI',
            'formation' => $formation,
            'slots' => Formations::autoFill($club->players()->get(), $formation),
            'is_active' => true,
        ]);

        return $club->fresh(['players', 'lineups']);
    }

    private function createMinimalFmSchema(): void
    {
        Schema::dropAllTables();

        Schema::create('users', function (Blueprint $table) {
            $table->id();
            $table->string('email')->unique();
            $table->string('username')->unique();
            $table->string('password_hash');
            $table->string('full_name');
            $table->boolean('is_active')->default(true);
            $table->timestamps();
        });
        Schema::create('clubs', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('owner_id');
            $table->string('name');
            $table->string('short_name', 5);
            $table->string('formation', 10)->default('4-3-3');
            $table->string('tactical_style', 30)->default('balanced');
            $table->timestamps();
        });
        Schema::create('club_players', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('club_id');
            $table->unsignedBigInteger('user_id')->nullable();
            $table->string('name');
            $table->unsignedTinyInteger('jersey_number');
            $table->string('position', 3);
            $table->unsignedTinyInteger('pace')->default(50);
            $table->unsignedTinyInteger('shooting')->default(50);
            $table->unsignedTinyInteger('passing')->default(50);
            $table->unsignedTinyInteger('defending')->default(50);
            $table->unsignedTinyInteger('physical')->default(50);
            $table->unsignedTinyInteger('overall_rating')->default(50);
            $table->timestamps();
        });
        Schema::create('lineups', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('club_id');
            $table->string('name');
            $table->string('formation', 10);
            $table->json('slots');
            $table->boolean('is_active')->default(false);
            $table->timestamps();
        });
    }
}
