<?php

namespace Tests\Unit;

use App\Models\Club;
use App\Models\ClubPlayer;
use App\Models\Lineup;
use App\Models\User;
use App\Services\FootballManagerAIService;
use App\Support\Formations;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Random\Engine\Mt19937;
use Random\Randomizer;
use Tests\TestCase;

class FootballManagerAIServiceTest extends TestCase
{
    use DatabaseTransactions;

    private FootballManagerAIService $service;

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

        $this->service = new FootballManagerAIService;
    }

    public function test_analyze_computes_line_averages_weak_spots_and_bench_gaps(): void
    {
        $owner = $this->makeUser('unit_fm_analyze');
        $club = Club::create([
            'owner_id' => $owner->id,
            'name' => 'Test Analysis FC',
            'short_name' => 'TAF',
            'formation' => '4-3-3',
            'tactical_style' => 'balanced',
        ]);

        // 11 starters in 4-3-3: GK, LB, CB, CB, RB, CM, CDM, CM, LW, ST, RW
        // Slot 0 (GK): natural GK ~80
        // Slot 1 (LB): weak LB (<65 OVR)
        // Slot 2 (CB): ST playing CB (out of position, -12 OVR)
        $roles = Formations::SLOTS['4-3-3'];
        $slots = [];

        foreach ($roles as $idx => $role) {
            $pos = $role;
            $stat = 78;

            if ($idx === 1) {
                // Weak rating < 65
                $stat = 54;
            } elseif ($idx === 2) {
                // Out of position: ST placed in CB slot
                $pos = 'ST';
                $stat = 74;
            }

            $player = ClubPlayer::create([
                'club_id' => $club->id,
                'name' => "Starter {$idx}",
                'jersey_number' => $idx + 1,
                'position' => $pos,
                'pace' => $stat,
                'shooting' => $stat,
                'passing' => $stat,
                'defending' => $stat,
                'physical' => $stat,
            ]);
            $slots[(string) $idx] = $player->id;
        }

        // Add 2 bench players (CM and ST), leaving GK, LB, CB, RB, CDM, CAM, LW, RW with 0 bench subs
        ClubPlayer::create([
            'club_id' => $club->id,
            'name' => 'Bench Mid',
            'jersey_number' => 20,
            'position' => 'CM',
            'pace' => 72,
            'shooting' => 72,
            'passing' => 72,
            'defending' => 72,
            'physical' => 72,
        ]);
        ClubPlayer::create([
            'club_id' => $club->id,
            'name' => 'Bench Striker',
            'jersey_number' => 21,
            'position' => 'ST',
            'pace' => 75,
            'shooting' => 75,
            'passing' => 75,
            'defending' => 75,
            'physical' => 75,
        ]);

        Lineup::create([
            'club_id' => $club->id,
            'name' => 'Matchday XI',
            'formation' => '4-3-3',
            'slots' => $slots,
            'is_active' => true,
        ]);

        $analysis = $this->service->analyze($club, '4-3-3');

        $this->assertSame('4-3-3', $analysis['formation']);
        $this->assertSame(11, $analysis['starters_count']);
        $this->assertArrayHasKey('attack', $analysis['line_ratings']);
        $this->assertArrayHasKey('midfield', $analysis['line_ratings']);
        $this->assertArrayHasKey('defense', $analysis['line_ratings']);
        $this->assertArrayHasKey('goalkeeper', $analysis['line_ratings']);

        $this->assertSame('ATK', $analysis['line_ratings']['attack']['code']);
        $this->assertSame('MID', $analysis['line_ratings']['midfield']['code']);
        $this->assertSame('DEF', $analysis['line_ratings']['defense']['code']);
        $this->assertSame('GK', $analysis['line_ratings']['goalkeeper']['code']);

        // Defense average reflects the 54-OVR LB and penalized out-of-position ST->CB (74 - 12 = 62)
        // (54 + 62 + 78 + 78) / 4 = 68.0
        $this->assertEqualsWithDelta(68.0, $analysis['line_ratings']['defense']['average'], 0.2);
        $this->assertEqualsWithDelta(78.0, $analysis['line_ratings']['attack']['average'], 0.2);

        $weakSlots = collect($analysis['weak_positions'])->pluck('slot_index')->all();
        $this->assertContains(1, $weakSlots);
        $this->assertContains(2, $weakSlots);

        $missingPositions = $analysis['bench_gaps']['missing_positions'];
        $this->assertContains('GK', $missingPositions);
        $this->assertContains('LB', $missingPositions);
        $this->assertContains('CB', $missingPositions);
        $this->assertNotContains('CM', $missingPositions);
        $this->assertNotContains('ST', $missingPositions);
    }

    public function test_counter_formation_matrix_returns_expected_recommendations(): void
    {
        $owner = $this->makeUser('unit_fm_counter');
        $club = $this->createFullClub($owner, 'Counter Test FC', 'CTF', '4-3-3', 75);

        $expected = [
            '4-3-3' => '4-2-3-1',
            '4-4-2' => '4-3-3',
            '3-5-2' => '4-3-3',
            '4-2-3-1' => '3-5-2',
        ];

        foreach ($expected as $opp => $rec) {
            $res = $this->service->recommendCounterFormation($opp, $club);
            $this->assertSame($opp, $res['opponent_formation']);
            $this->assertSame($rec, $res['recommended_formation']);
            $this->assertNotEmpty($res['explanation']);
            $this->assertNotEmpty($res['key_tactics']);
            $this->assertGreaterThan(0, $res['squad_fit_score']);
        }
    }

    public function test_qa_answers_vietnamese_and_english_weakness_questions_from_real_metrics(): void
    {
        $owner = $this->makeUser('unit_fm_qa');
        $club = $this->createFullClub($owner, 'Saigon Test FC', 'SGT', '4-3-3', 78);

        // Make slot 1 (LB) a weak 55 OVR player
        $lb = $club->players()->where('position', 'LB')->firstOrFail();
        $lb->update(['pace' => 55, 'shooting' => 55, 'passing' => 55, 'defending' => 55, 'physical' => 55]);

        $viRes = $this->service->answerQuestion($club->fresh(['players', 'lineups']), 'Đội hình yếu ở đâu?');
        $this->assertSame('vi', $viRes['language']);
        $this->assertStringContainsString('55', $viRes['answer']);
        $this->assertStringContainsString('DEF', $viRes['answer']);

        $enRes = $this->service->answerQuestion($club->fresh(['players', 'lineups']), 'Where is my lineup weak?');
        $this->assertSame('en', $enRes['language']);
        $this->assertStringContainsString('Defense', $enRes['answer']);
        $this->assertStringContainsString('55', $enRes['answer']);

        $counterRes = $this->service->answerQuestion($club->fresh(['players', 'lineups']), 'How should I counter 4-4-2?');
        $this->assertStringContainsString('4-3-3', $counterRes['answer']);
    }

    public function test_poisson_simulator_produces_calibrated_probabilities_and_events(): void
    {
        $owner = $this->makeUser('unit_fm_sim');
        $strongClub = $this->createFullClub($owner, 'Strong Dragons', 'STR', '4-3-3', 86);
        $weakClub = $this->createFullClub($owner, 'Weak Minnows', 'WEK', '4-4-2', 56);

        $sim = $this->service->simulateMatch($strongClub, $weakClub, 1000, seed: 42);

        $this->assertGreaterThan($sim['expected_goals']['away'], $sim['expected_goals']['home']);
        $this->assertSame(1000, $sim['probabilities']['iterations']);
        $this->assertGreaterThan($sim['probabilities']['away_win'], $sim['probabilities']['home_win']);
        $this->assertSame(
            1000,
            $sim['probabilities']['home_wins_count']
            + $sim['probabilities']['draws_count']
            + $sim['probabilities']['away_wins_count'],
        );
        $this->assertEqualsWithDelta(
            100.0,
            $sim['probabilities']['home_win'] + $sim['probabilities']['draw'] + $sim['probabilities']['away_win'],
            0.2,
        );

        $events = $sim['simulated_match']['events'];
        $goalEvents = array_filter($events, fn ($e) => $e['type'] === 'goal');
        $this->assertCount(
            $sim['simulated_match']['home_goals'] + $sim['simulated_match']['away_goals'],
            $goalEvents,
        );

        // Verify event minutes are chronologically ordered and within match duration
        $prevMinute = 0;
        foreach ($events as $ev) {
            $this->assertGreaterThanOrEqual(1, $ev['minute']);
            $this->assertLessThanOrEqual(90, $ev['minute']);
            $this->assertGreaterThanOrEqual($prevMinute, $ev['minute']);
            $prevMinute = $ev['minute'];
        }
    }

    public function test_sample_poisson_empirical_mean_matches_lambda(): void
    {
        $rng = new Randomizer(new Mt19937(12345));
        $lambda = 1.85;
        $sum = 0;
        $n = 2000;

        for ($i = 0; $i < $n; $i++) {
            $sample = $this->service->samplePoisson($lambda, $rng);
            $this->assertGreaterThanOrEqual(0, $sample);
            $sum += $sample;
        }

        $this->assertEqualsWithDelta($lambda, $sum / $n, 0.15);
    }

    private function makeUser(string $prefix): User
    {
        $suffix = uniqid();

        return User::create([
            'email' => "{$prefix}_{$suffix}@example.com",
            'username' => "{$prefix}_{$suffix}",
            'password_hash' => Hash::make('Password123!'),
            'full_name' => "User {$prefix}",
            'is_active' => true,
        ]);
    }

    private function createFullClub(User $owner, string $name, string $short, string $formation, int $stat): Club
    {
        $club = Club::create([
            'owner_id' => $owner->id,
            'name' => $name,
            'short_name' => $short,
            'formation' => $formation,
            'tactical_style' => 'balanced',
        ]);

        $positions = ['GK', 'GK', 'CB', 'CB', 'CB', 'LB', 'RB', 'CDM', 'CM', 'CM', 'CAM', 'LW', 'RW', 'ST', 'ST'];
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
