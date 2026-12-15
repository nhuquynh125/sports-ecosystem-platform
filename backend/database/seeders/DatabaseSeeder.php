<?php

namespace Database\Seeders;

use App\Models\AthleteProfile;
use App\Models\Benchmark;
use App\Models\Role;
use App\Models\ScoutingReport;
use App\Models\Sport;
use App\Models\SportReferenceProfile;
use App\Models\User;
use App\Models\Watchlist;
use App\Services\SportScoutService;
use Illuminate\Database\Console\Seeds\WithoutModelEvents;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;

/**
 * Seeds SportScout AI: sports, benchmarks, KNN reference exemplars, demo accounts,
 * 44 athlete profiles and one generated scouting report each. Deterministic and re-runnable.
 */
class DatabaseSeeder extends Seeder
{
    use WithoutModelEvents;

    private const ATHLETE_COUNT = 44;

    private const EXEMPLARS_PER_SPORT = 14;

    private const PASSWORD = 'Password123!';

    /** [mean, std_dev] of a competitive amateur athlete in each sport. */
    private const SPORTS = [
        'football' => [
            'name' => 'Football', 'description' => 'Association football (soccer)',
            'features' => [
                'height_cm' => [174, 6], 'weight_kg' => [68, 7], 'sprint_100m_sec' => [12.8, 0.6],
                'run_5km_min' => [24.5, 2.5], 'vertical_jump_cm' => [48, 7], 'agility_sec' => [10.8, 0.6],
                'endurance_level' => [7.0, 1.3],
            ],
            'weights' => ['sprint_100m_sec' => 2.0, 'run_5km_min' => 2.5, 'vertical_jump_cm' => 1.0, 'agility_sec' => 2.0, 'endurance_level' => 2.5],
        ],
        'basketball' => [
            'name' => 'Basketball', 'description' => 'Indoor 5v5 basketball',
            'features' => [
                'height_cm' => [183, 8], 'weight_kg' => [76, 9], 'sprint_100m_sec' => [12.6, 0.6],
                'run_5km_min' => [27, 3], 'vertical_jump_cm' => [58, 8], 'agility_sec' => [10.6, 0.5],
                'endurance_level' => [6.0, 1.4],
            ],
            'weights' => ['sprint_100m_sec' => 1.5, 'run_5km_min' => 1.0, 'vertical_jump_cm' => 3.0, 'agility_sec' => 2.0, 'endurance_level' => 1.5, 'height_cm' => 2.5],
        ],
        'badminton' => [
            'name' => 'Badminton', 'description' => 'Singles and doubles badminton',
            'features' => [
                'height_cm' => [172, 7], 'weight_kg' => [64, 7], 'sprint_100m_sec' => [13.2, 0.7],
                'run_5km_min' => [26, 3], 'vertical_jump_cm' => [45, 7], 'agility_sec' => [10.4, 0.5],
                'endurance_level' => [6.5, 1.4],
            ],
            'weights' => ['sprint_100m_sec' => 1.0, 'run_5km_min' => 1.5, 'vertical_jump_cm' => 1.5, 'agility_sec' => 3.0, 'endurance_level' => 2.5],
        ],
        'volleyball' => [
            'name' => 'Volleyball', 'description' => 'Indoor volleyball',
            'features' => [
                'height_cm' => [182, 8], 'weight_kg' => [74, 8], 'sprint_100m_sec' => [13.0, 0.7],
                'run_5km_min' => [28, 3], 'vertical_jump_cm' => [60, 8], 'agility_sec' => [10.9, 0.6],
                'endurance_level' => [5.8, 1.4],
            ],
            'weights' => ['sprint_100m_sec' => 1.0, 'run_5km_min' => 0.5, 'vertical_jump_cm' => 3.5, 'agility_sec' => 1.5, 'endurance_level' => 1.5, 'height_cm' => 2.5],
        ],
        'athletics' => [
            'name' => 'Athletics', 'description' => 'Track and field (sprint / jump focus)',
            'features' => [
                'height_cm' => [176, 7], 'weight_kg' => [66, 6], 'sprint_100m_sec' => [11.6, 0.5],
                'run_5km_min' => [21.0, 2.3], 'vertical_jump_cm' => [55, 7], 'agility_sec' => [10.3, 0.5],
                'endurance_level' => [8.0, 1.2],
            ],
            'weights' => ['sprint_100m_sec' => 3.5, 'run_5km_min' => 1.5, 'vertical_jump_cm' => 2.0, 'agility_sec' => 1.5, 'endurance_level' => 2.0],
        ],
    ];

    private const LOWER_IS_BETTER = ['sprint_100m_sec', 'run_5km_min', 'agility_sec'];

    private const PERFORMANCE = ['sprint_100m_sec', 'run_5km_min', 'vertical_jump_cm', 'agility_sec', 'endurance_level'];

    private const LAST_NAMES = ['Nguyễn', 'Trần', 'Lê', 'Phạm', 'Hoàng', 'Huỳnh', 'Phan', 'Vũ', 'Võ', 'Đặng', 'Bùi', 'Đỗ'];

    private const MIDDLE_NAMES = ['Văn', 'Hữu', 'Minh', 'Quốc', 'Thanh', 'Đức', 'Ngọc', 'Thị', 'Hoài', 'Anh'];

    private const FIRST_NAMES = ['Anh', 'Bình', 'Cường', 'Dũng', 'Hải', 'Hiếu', 'Khoa', 'Long', 'Nam', 'Phúc', 'Quân', 'Sơn', 'Tâm', 'Thắng', 'Trang', 'Vy', 'Linh', 'Mai', 'Hà', 'Lan'];

    public function run(): void
    {
        mt_srand(20260101); // deterministic data

        DB::transaction(function () {
            $sports = $this->seedSports();
            $this->seedBenchmarks($sports);
            $this->seedReferenceProfiles($sports);
            $coach = $this->seedAccounts();
            $profiles = $this->seedAthletes($sports);
            $this->seedReports($profiles);
            $this->seedWatchlist($coach, $profiles);
        });

        $this->call(FootballManagerSeeder::class);
        $this->call(EcosystemDemoSeeder::class);
    }

    /** @return array<string,Sport> keyed by slug */
    private function seedSports(): array
    {
        $out = [];
        foreach (self::SPORTS as $slug => $def) {
            $out[$slug] = Sport::firstOrCreate(
                ['slug' => $slug],
                ['name' => $def['name'], 'description' => $def['description'], 'is_active' => true],
            );
        }

        return $out;
    }

    private function seedBenchmarks(array $sports): void
    {
        foreach (self::SPORTS as $slug => $def) {
            foreach ($def['weights'] as $metric => $weight) {
                [$mean, $std] = $def['features'][$metric];
                Benchmark::updateOrCreate(
                    ['sport_id' => $sports[$slug]->id, 'metric_name' => $metric],
                    ['mean_value' => $mean, 'std_dev' => $std, 'weight' => $weight, 'lower_is_better' => in_array($metric, self::LOWER_IS_BETTER, true)],
                );
            }
        }
    }

    /** KNN training set: exemplar athletes sampled around each sport's profile. */
    private function seedReferenceProfiles(array $sports): void
    {
        foreach (self::SPORTS as $slug => $def) {
            if (SportReferenceProfile::where('sport_id', $sports[$slug]->id)->exists()) {
                continue;
            }
            for ($i = 0; $i < self::EXEMPLARS_PER_SPORT; $i++) {
                $row = ['sport_id' => $sports[$slug]->id];
                foreach ($def['features'] as $metric => [$mean, $std]) {
                    $row[$metric] = $this->clamp($metric, $this->gauss($mean, $std * 0.9), false);
                }
                SportReferenceProfile::create($row);
            }
        }
    }

    private function seedAccounts(): User
    {
        $hash = Hash::make(self::PASSWORD);
        $accounts = [
            ['admin@sporthub.local', 'admin', 'Quản Trị Viên', 'admin'],
            ['coach@sporthub.local', 'coach', 'Huấn Luyện Viên Minh', 'coach'],
            ['player@sporthub.local', 'player', 'Người Chơi Nam', 'player'],
            ['organizer@sporthub.local', 'organizer', 'Ban Tổ Chức', 'organizer'],
            ['owner@sporthub.local', 'owner', 'Chủ Sân', 'venue_owner'],
        ];
        $coach = null;
        foreach ($accounts as [$email, $username, $name, $role]) {
            $user = $this->makeUser($email, $username, $name, $role, $hash, allowScouting: $role === 'player');
            if ($role === 'coach') {
                $coach = $user;
            }
        }

        return $coach;
    }

    /** @return list<AthleteProfile> */
    private function seedAthletes(array $sports): array
    {
        $hash = Hash::make(self::PASSWORD);
        $slugs = array_keys(self::SPORTS);
        $profiles = [];

        for ($n = 1; $n <= self::ATHLETE_COUNT; $n++) {
            $def = self::SPORTS[$slugs[($n - 1) % count($slugs)]];
            $ability = $this->gauss(0.2, 0.9); // overall talent: shifts every performance metric

            $metrics = [];
            foreach ($def['features'] as $metric => [$mean, $std]) {
                if (in_array($metric, self::PERFORMANCE, true)) {
                    $z = $ability + $this->gauss(0, 0.6);
                    $z = in_array($metric, self::LOWER_IS_BETTER, true) ? -$z : $z;
                } else {
                    $z = $this->gauss(0, 1);
                }
                $metrics[$metric] = $this->clamp($metric, $mean + $z * $std, true);
            }

            $name = self::LAST_NAMES[mt_rand(0, count(self::LAST_NAMES) - 1)].' '
                .self::MIDDLE_NAMES[mt_rand(0, count(self::MIDDLE_NAMES) - 1)].' '
                .self::FIRST_NAMES[mt_rand(0, count(self::FIRST_NAMES) - 1)];
            $age = mt_rand(16, 34);
            $gender = mt_rand(0, 99) < 55 ? 'male' : 'female';

            $user = $this->makeUser(sprintf('athlete%02d@example.com', $n), sprintf('athlete_%02d', $n), $name, 'player', $hash, allowScouting: true);
            $profiles[] = AthleteProfile::firstOrCreate(['user_id' => $user->id], ['age' => $age, 'gender' => $gender] + $metrics);
        }

        return $profiles;
    }

    private function seedReports(array $profiles): void
    {
        $scout = app(SportScoutService::class); // resolved after the reference data exists
        foreach ($profiles as $profile) {
            if (! ScoutingReport::where('athlete_profile_id', $profile->id)->exists()) {
                $scout->evaluateAndStore($profile);
            }
        }
    }

    private function seedWatchlist(User $coach, array $profiles): void
    {
        foreach (array_slice($profiles, 0, 3) as $i => $profile) {
            Watchlist::firstOrCreate(
                ['coach_id' => $coach->id, 'athlete_profile_id' => $profile->id],
                ['notes' => ['Fast over 100 m, worth a trial.', 'Strong jumper, check agility.', 'Consistent all-rounder.'][$i]],
            );
        }
    }

    // ------------------------------------------------------------------ helpers

    private function makeUser(string $email, string $username, string $fullName, string $role, string $hash, bool $allowScouting): User
    {
        $user = User::firstOrCreate(['email' => $email], [
            'username' => $username, 'password_hash' => $hash, 'full_name' => $fullName,
            'is_active' => true, 'allow_scouting' => $allowScouting,
        ]);
        $roleId = Role::where('name', $role)->value('id');
        if ($roleId) {
            $user->roles()->syncWithoutDetaching([$roleId => ['assigned_at' => now()]]);
        }

        return $user;
    }

    /** Box-Muller normal sample from the seeded mt_rand stream. */
    private function gauss(float $mean, float $std): float
    {
        $u1 = (mt_rand() + 1) / (mt_getrandmax() + 2);
        $u2 = mt_rand() / (mt_getrandmax() + 1);

        return $mean + $std * sqrt(-2 * log($u1)) * cos(2 * M_PI * $u2);
    }

    /** Keep generated values physically plausible and round them like a real measurement. */
    private function clamp(string $metric, float $v, bool $integerEndurance): float|int
    {
        return match ($metric) {
            'height_cm' => round(min(215, max(145, $v)), 1),
            'weight_kg' => round(min(120, max(42, $v)), 1),
            'sprint_100m_sec' => round(min(20, max(10.2, $v)), 2),
            'run_5km_min' => round(min(45, max(14.5, $v)), 2),
            'vertical_jump_cm' => round(min(95, max(18, $v)), 1),
            'agility_sec' => round(min(16, max(8.8, $v)), 2),
            'endurance_level' => $integerEndurance ? (int) min(10, max(1, round($v))) : round(min(10, max(1, $v)), 2),
            default => $v,
        };
    }
}
