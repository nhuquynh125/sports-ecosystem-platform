<?php

namespace Tests\Feature;

use App\Models\Benchmark;
use App\Models\Role;
use App\Models\Sport;
use App\Models\SportReferenceProfile;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use PHPOpenSourceSaver\JWTAuth\Facades\JWTAuth;
use Tests\TestCase;

abstract class FeatureTestCase extends TestCase
{
    use DatabaseTransactions;

    public function createApplication()
    {
        $app = parent::createApplication();
        if (! extension_loaded('pdo_sqlite') && $app['config']->get('database.default') === 'sqlite') {
            $app['config']->set('database.default', 'mysql');
            $app['config']->set('database.connections.mysql.database', 'sports_ecosystem');
        }

        return $app;
    }

    protected function setUpTraits()
    {
        $driver = config('database.default');
        if ($driver === 'sqlite' || ($driver === 'pgsql' && app()->environment('testing'))) {
            $needsMigrate = ! Schema::hasTable('tournaments')
                || ! Schema::hasTable('training_plans')
                || ! Schema::hasTable('clubs')
                || ! Schema::hasTable('scouting_reports');

            if ($needsMigrate) {
                $this->artisan('migrate:fresh');
            }

            $this->seedCoreRolesAndSports();
        }

        return parent::setUpTraits();
    }

    protected function seedCoreRolesAndSports(): void
    {
        $roles = [
            ['name' => 'admin', 'description' => 'Administrator'],
            ['name' => 'player', 'description' => 'Player'],
            ['name' => 'venue_owner', 'description' => 'Venue owner'],
            ['name' => 'organizer', 'description' => 'Tournament organizer'],
            ['name' => 'coach', 'description' => 'Coach'],
        ];
        foreach ($roles as $r) {
            Role::firstOrCreate(['name' => $r['name']], ['description' => $r['description']]);
        }

        $sports = [
            ['slug' => 'football', 'name' => 'Football', 'description' => 'Association football'],
            ['slug' => 'basketball', 'name' => 'Basketball', 'description' => 'Indoor basketball'],
            ['slug' => 'badminton', 'name' => 'Badminton', 'description' => 'Badminton'],
            ['slug' => 'volleyball', 'name' => 'Volleyball', 'description' => 'Volleyball'],
            ['slug' => 'athletics', 'name' => 'Athletics', 'description' => 'Track and field'],
            ['slug' => 'running', 'name' => 'Running', 'description' => 'Road & track running'],
        ];
        foreach ($sports as $s) {
            Sport::firstOrCreate(
                ['slug' => $s['slug']],
                ['name' => $s['name'], 'description' => $s['description'], 'is_active' => true],
            );
        }
    }

    protected function ensureScoutReferenceData(): void
    {
        $this->seedCoreRolesAndSports();

        if (Benchmark::count() > 0 && SportReferenceProfile::count() >= 10) {
            return;
        }

        $defs = [
            'football' => [
                'features' => ['height_cm' => [174, 6], 'weight_kg' => [68, 7], 'sprint_100m_sec' => [12.8, 0.6], 'run_5km_min' => [24.5, 2.5], 'vertical_jump_cm' => [48, 7], 'agility_sec' => [10.8, 0.6], 'endurance_level' => [7.0, 1.3]],
                'weights' => ['sprint_100m_sec' => 2.0, 'run_5km_min' => 2.5, 'vertical_jump_cm' => 1.0, 'agility_sec' => 2.0, 'endurance_level' => 2.5],
            ],
            'basketball' => [
                'features' => ['height_cm' => [183, 8], 'weight_kg' => [76, 9], 'sprint_100m_sec' => [12.6, 0.6], 'run_5km_min' => [27.0, 3.0], 'vertical_jump_cm' => [58, 8], 'agility_sec' => [10.6, 0.5], 'endurance_level' => [6.0, 1.4]],
                'weights' => ['sprint_100m_sec' => 1.5, 'run_5km_min' => 1.0, 'vertical_jump_cm' => 3.0, 'agility_sec' => 2.0, 'endurance_level' => 1.5, 'height_cm' => 2.5],
            ],
            'athletics' => [
                'features' => ['height_cm' => [176, 7], 'weight_kg' => [66, 6], 'sprint_100m_sec' => [11.6, 0.5], 'run_5km_min' => [21.0, 2.3], 'vertical_jump_cm' => [55, 7], 'agility_sec' => [10.3, 0.5], 'endurance_level' => [8.0, 1.2]],
                'weights' => ['sprint_100m_sec' => 3.5, 'run_5km_min' => 1.5, 'vertical_jump_cm' => 2.0, 'agility_sec' => 1.5, 'endurance_level' => 2.0],
            ],
        ];
        $lowerIsBetter = ['sprint_100m_sec', 'run_5km_min', 'agility_sec'];

        foreach ($defs as $slug => $def) {
            $sport = Sport::where('slug', $slug)->firstOrFail();
            foreach ($def['weights'] as $metric => $weight) {
                [$mean, $std] = $def['features'][$metric];
                Benchmark::updateOrCreate(
                    ['sport_id' => $sport->id, 'metric_name' => $metric],
                    ['mean_value' => $mean, 'std_dev' => $std, 'weight' => $weight, 'lower_is_better' => in_array($metric, $lowerIsBetter, true)],
                );
            }

            if (SportReferenceProfile::where('sport_id', $sport->id)->count() < 5) {
                for ($i = 0; $i < 6; $i++) {
                    $row = ['sport_id' => $sport->id];
                    foreach ($def['features'] as $metric => [$mean, $std]) {
                        $delta = (($i - 2.5) / 5.0) * $std;
                        $row[$metric] = round($mean + $delta, 2);
                    }
                    SportReferenceProfile::create($row);
                }
            }
        }
    }

    /** @return array{0: User, 1: string} */
    protected function makeUserWithRole(string $roleName = 'player', string $prefix = 'usr', bool $allowScouting = true): array
    {
        $suffix = str_replace('.', '', uniqid('', true));
        $user = User::create([
            'email' => "{$prefix}_{$suffix}@example.com",
            'username' => "{$prefix}_{$suffix}",
            'password_hash' => Hash::make('Password123!'),
            'full_name' => ucfirst($prefix)." {$suffix}",
            'is_active' => true,
            'allow_scouting' => $allowScouting,
        ]);

        $role = Role::firstOrCreate(['name' => $roleName]);
        $user->roles()->attach($role->id, ['assigned_at' => now()]);
        $user->load('roles');

        $token = JWTAuth::fromUser($user);

        return [$user, $token];
    }
}
