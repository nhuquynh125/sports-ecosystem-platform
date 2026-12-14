<?php

namespace Database\Seeders;

use Database\Seeders\Concerns\SeedsSportIQ;
use Faker\Factory as FakerFactory;
use Faker\Generator;
use Illuminate\Database\Seeder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

/**
 * SportHub demo data: 5 sports, 300 users across the 5 roles, profiles + availability,
 * venues / courts / bookings, teams, tournaments (+ fixtures), pickup matches with chat,
 * and SportIQ workouts / goals / performance_metrics (see Concerns/SeedsSportIQ).
 *
 * Deterministic: the same Faker seed gives the same data on every `migrate:fresh --seed`.
 * Uses the query builder only (no Eloquent models), so it is independent of model fillables.
 */
class DatabaseSeeder extends Seeder
{
    use SeedsSportIQ;

    private const PASSWORD = 'Password123!';
    private const SEED = 20260613;

    /** Total users per role (demo account included in each count) => 300 users. */
    private const ROLE_PLAN = [
        'admin' => 4,
        'player' => 240,
        'venue_owner' => 20,
        'organizer' => 12,
        'coach' => 24,
    ];

    /** role => [username, full name]; email is "<username>@sporthub.local". */
    private const DEMO = [
        'admin' => ['admin', 'Admin SportHub'],
        'player' => ['player', 'Trần Minh Quân'],
        'venue_owner' => ['owner', 'Lê Thu Hà'],
        'organizer' => ['organizer', 'Phạm Quốc Bảo'],
        'coach' => ['coach', 'Võ Hoàng Nam'],
    ];

    private const SPORTS = [
        'football' => [
            'name' => 'Football', 'desc' => '5-a-side, 7-a-side and 11-a-side football',
            'surfaces' => ['turf', 'grass'], 'label' => 'Pitch', 'price' => [250000, 600000],
            'max' => [10, 14], 'duration' => 90, 'suffix' => 'FC',
            'positions' => ['Goalkeeper', 'Defender', 'Midfielder', 'Forward'],
        ],
        'badminton' => [
            'name' => 'Badminton', 'desc' => 'Singles and doubles badminton',
            'surfaces' => ['wood', 'synthetic'], 'label' => 'Court', 'price' => [60000, 120000],
            'max' => [4, 6], 'duration' => 60, 'suffix' => 'Badminton Club',
            'positions' => ['Singles', 'Doubles', 'Mixed doubles'],
        ],
        'basketball' => [
            'name' => 'Basketball', 'desc' => 'Half-court and full-court basketball',
            'surfaces' => ['hard', 'wood'], 'label' => 'Court', 'price' => [150000, 300000],
            'max' => [8, 10], 'duration' => 90, 'suffix' => 'Hoops',
            'positions' => ['Point guard', 'Shooting guard', 'Small forward', 'Power forward', 'Center'],
        ],
        'running' => [
            'name' => 'Running', 'desc' => 'Track sessions, road and trail running groups',
            'surfaces' => ['track'], 'label' => 'Track', 'price' => [30000, 60000],
            'max' => [6, 12], 'duration' => 60, 'suffix' => 'Runners',
            'positions' => ['Sprinter', 'Middle distance', 'Long distance', 'Trail'],
        ],
        'tennis' => [
            'name' => 'Tennis', 'desc' => 'Singles and doubles tennis',
            'surfaces' => ['hard', 'clay'], 'label' => 'Court', 'price' => [150000, 300000],
            'max' => [2, 4], 'duration' => 90, 'suffix' => 'Tennis Club',
            'positions' => ['Singles', 'Doubles', 'Baseline', 'Serve and volley'],
        ],
    ];

    private const SPORT_WEIGHTS = ['football' => 35, 'badminton' => 25, 'basketball' => 15, 'tennis' => 15, 'running' => 10];
    private const SKILL_WEIGHTS = ['beginner' => 25, 'intermediate' => 40, 'advanced' => 25, 'pro' => 10];
    private const CITY_WEIGHTS = ['Da Nang' => 55, 'Ho Chi Minh City' => 25, 'Hanoi' => 20];

    private const CITIES = [
        'Da Nang' => [
            'short' => 'Da Nang', 'lat' => 16.0544, 'lng' => 108.2022,
            'districts' => ['Hải Châu', 'Thanh Khê', 'Sơn Trà', 'Ngũ Hành Sơn', 'Liên Chiểu', 'Cẩm Lệ'],
        ],
        'Ho Chi Minh City' => [
            'short' => 'Saigon', 'lat' => 10.7769, 'lng' => 106.7009,
            'districts' => ['Quận 1', 'Quận 7', 'Thủ Đức', 'Bình Thạnh', 'Tân Bình'],
        ],
        'Hanoi' => [
            'short' => 'Hanoi', 'lat' => 21.0285, 'lng' => 105.8542,
            'districts' => ['Cầu Giấy', 'Đống Đa', 'Hai Bà Trưng', 'Thanh Xuân', 'Nam Từ Liêm'],
        ],
    ];

    private const MASCOTS = ['Phoenix', 'Dragons', 'Tigers', 'Eagles', 'Thunder', 'Storm', 'Titans', 'Wolves', 'Falcons',
        'Sharks', 'Vipers', 'Panthers', 'Knights', 'Comets', 'Rockets', 'Lions', 'Cobras', 'Hawks', 'Warriors', 'Blaze'];

    private const BIOS = [
        'Plays for fun, always on time.', 'Looking for a regular weekend group.', 'Competitive but friendly.',
        'Returning after a long break, taking it easy.', 'Fitness first, scoreline second.', 'Happy to play any position.',
        'Evenings after work are best for me.', 'Love team sports and post-game coffee.',
    ];

    private const CHAT_LINES = [
        'See you all there!', 'I can bring the ball.', 'Running 5 minutes late, start without me.',
        'Is the court booked already?', 'Anyone need a ride?', 'Parking is free after 6pm.', 'Great game last time 👏',
        'I will bring water for everyone.', 'Confirming, I will be there.', 'Can we start at 18:15 instead?',
        'Bring a light and a dark shirt.', 'Thanks for organising!',
    ];

    private Generator $faker;
    private Carbon $now;
    private Carbon $today;
    private string $passwordHash;

    /** @var array<string,int> slug => id */
    private array $sportIds = [];
    /** @var array<string,int> */
    private array $roleIds = [];
    /** @var array<string,int[]> role => user ids */
    private array $usersByRole = [];
    /** @var array<int,string> user id => full name */
    private array $userName = [];
    /** @var array<string,int> role => demo user id */
    private array $demo = [];
    /** @var array<int,string> player user id => sport slug */
    private array $playerSport = [];
    /** @var array<int,string> player user id => city */
    private array $playerCity = [];
    /** @var array<string,int[]> sport slug => player ids */
    private array $playersBySport = [];
    /** @var array<int,array<string,mixed>> */
    private array $venues = [];
    /** @var array<int,array<string,mixed>> */
    private array $courts = [];
    /** @var array<string,bool> court|date|hour => taken */
    private array $usedSlots = [];
    /** @var array<int,array<string,mixed>> */
    private array $teams = [];
    /** @var array<string,int[]> sport slug => team ids */
    private array $teamsBySport = [];
    /** @var array<int,array<string,mixed>> */
    private array $tournaments = [];
    /** @var array<string,int> */
    private array $counts = [];
    /** @var array<int,array<string,mixed>> */
    private array $notificationRows = [];

    public function run(): void
    {
        if (DB::table('users')->where('email', 'admin@sporthub.local')->exists()) {
            $this->command?->warn('Seed data already present. Run `php artisan migrate:fresh --seed` for a clean reseed.');
            return;
        }

        $this->faker = FakerFactory::create('vi_VN');
        $this->faker->seed(self::SEED);
        $this->now = Carbon::now();
        $this->today = Carbon::today();
        $this->passwordHash = Hash::make(self::PASSWORD);

        DB::transaction(function (): void {
            $this->seedSports();
            $this->seedUsers();
            $this->seedPlayerProfiles();
            $this->seedVenuesAndCourts();
            $this->seedBookings();
            $this->seedTeams();
            $this->seedTournaments();
            $this->seedPickupMatches();
            $this->seedNotifications();
            $this->seedSportIQ();
        });

        $this->command?->info('SportHub seed complete: ' . json_encode($this->counts));
        $this->command?->info('Demo logins (password ' . self::PASSWORD . '): '
            . 'admin@, player@, owner@, organizer@, coach@sporthub.local');
    }

    // ------------------------------------------------------------------ helpers

    private function pick(array $items): mixed
    {
        return $this->faker->randomElement($items);
    }

    private function chance(int $pct): bool
    {
        return $this->faker->boolean($pct);
    }

    private function between(int $a, int $b): int
    {
        return $this->faker->numberBetween($a, $b);
    }

    /** @return array<int,mixed> */
    private function sample(array $items, int $n): array
    {
        $n = min($n, count($items));
        return $n > 0 ? array_values($this->faker->randomElements(array_values($items), $n, false)) : [];
    }

    private function weighted(array $weights): string
    {
        $roll = $this->between(1, (int) array_sum($weights));
        foreach ($weights as $key => $weight) {
            $roll -= $weight;
            if ($roll <= 0) {
                return (string) $key;
            }
        }
        return (string) array_key_first($weights);
    }

    private function ts(Carbon $c): string
    {
        return $c->toDateTimeString();
    }

    private function insertChunks(string $table, array $rows, int $size = 200): void
    {
        foreach (array_chunk($rows, $size) as $chunk) {
            DB::table($table)->insert($chunk);
        }
        $this->counts[$table] = ($this->counts[$table] ?? 0) + count($rows);
    }

    private function insertGetId(string $table, array $row): int
    {
        $this->counts[$table] = ($this->counts[$table] ?? 0) + 1;
        return (int) DB::table($table)->insertGetId($row);
    }

    private function notify(int $userId, string $type, string $title, ?string $body, array $data, ?Carbon $at = null, ?bool $read = null): void
    {
        $at ??= $this->now->copy()->subHours($this->between(1, 72));
        $isRead = $read ?? $this->chance(35);
        $this->notificationRows[] = [
            'user_id' => $userId,
            'type' => $type,
            'title' => Str::limit($title, 150, ''),
            'body' => $body,
            'data' => json_encode($data, JSON_UNESCAPED_UNICODE),
            'is_read' => $isRead,
            'read_at' => $isRead ? $this->ts($at->copy()->addMinutes($this->between(1, 600))) : null,
            'created_at' => $this->ts($at),
        ];
    }

    private function pickCity(): string
    {
        return $this->weighted(self::CITY_WEIGHTS);
    }

    // ------------------------------------------------------------------ sports

    private function seedSports(): void
    {
        foreach (self::SPORTS as $slug => $cfg) {
            $this->sportIds[$slug] = $this->insertGetId('sports', [
                'name' => $cfg['name'],
                'slug' => $slug,
                'description' => $cfg['desc'],
                'is_active' => true,
                'created_at' => $this->ts($this->now),
                'updated_at' => $this->ts($this->now),
            ]);
        }
        $this->roleIds = DB::table('roles')->pluck('id', 'name')->map(fn ($id) => (int) $id)->all();
        foreach (array_keys(self::ROLE_PLAN) as $role) {
            if (!isset($this->roleIds[$role])) {
                throw new \RuntimeException("Role '{$role}' is missing - the core migration seeds it.");
            }
        }
    }

    // ------------------------------------------------------------------ users

    private function seedUsers(): void
    {
        $specs = [];
        foreach (self::DEMO as $role => [$username, $fullName]) {
            $specs[] = ['roles' => [$role], 'username' => $username, 'full_name' => $fullName, 'demo' => $role];
        }

        $serial = 0;
        foreach (self::ROLE_PLAN as $role => $total) {
            for ($i = 1; $i < $total; $i++) {
                $serial++;
                $name = $this->faker->name();
                $username = Str::limit(Str::slug($name, ''), 40, '') . str_pad((string) $serial, 3, '0', STR_PAD_LEFT);
                $roles = [$role];
                if ($role === 'coach' && $i % 3 === 0) {
                    $roles[] = 'player'; // some coaches also play
                }
                $specs[] = ['roles' => $roles, 'username' => $username, 'full_name' => $name, 'demo' => null, 'serial' => $serial];
            }
        }

        $roleRows = [];
        foreach ($specs as $spec) {
            $isDemo = $spec['demo'] !== null;
            $createdAt = $this->now->copy()->subDays($this->between(5, 240));
            $locked = !$isDemo && in_array('player', $spec['roles'], true) && ($spec['serial'] ?? 0) % 60 === 0;
            $userId = $this->insertGetId('users', [
                'email' => $spec['username'] . '@sporthub.local',
                'username' => $spec['username'],
                'password_hash' => $this->passwordHash,
                'full_name' => $spec['full_name'],
                'phone' => Str::limit((string) $this->faker->phoneNumber(), 30, ''),
                'avatar_url' => null,
                'date_of_birth' => $this->today->copy()->subYears($this->between(18, 45))->subDays($this->between(0, 364))->toDateString(),
                'is_active' => !$locked,
                'allow_scouting' => in_array('player', $spec['roles'], true) && $this->chance(60),
                'last_login_at' => $this->chance(70) ? $this->ts($this->now->copy()->subHours($this->between(1, 720))) : null,
                'created_at' => $this->ts($createdAt),
                'updated_at' => $this->ts($createdAt),
            ]);
            $this->userName[$userId] = $spec['full_name'];
            foreach ($spec['roles'] as $role) {
                $this->usersByRole[$role][] = $userId;
                $roleRows[] = ['user_id' => $userId, 'role_id' => $this->roleIds[$role], 'assigned_at' => $this->ts($createdAt)];
            }
            if ($isDemo) {
                $this->demo[$spec['demo']] = $userId;
            }
        }
        $this->insertChunks('user_roles', $roleRows);
    }

    // ------------------------------------------------------------------ player profiles

    private function seedPlayerProfiles(): void
    {
        $availability = [];
        foreach ($this->usersByRole['player'] as $userId) {
            $isDemo = $userId === $this->demo['player'];
            $slug = $isDemo ? 'football' : $this->weighted(self::SPORT_WEIGHTS);
            $city = $isDemo ? 'Da Nang' : $this->pickCity();
            $cfg = self::CITIES[$city];
            $created = $this->now->copy()->subDays($this->between(1, 200));

            $profileId = $this->insertGetId('player_profiles', [
                'user_id' => $userId,
                'sport_id' => $this->sportIds[$slug],
                'skill_level' => $isDemo ? 'intermediate' : $this->weighted(self::SKILL_WEIGHTS),
                'position' => $this->pick(self::SPORTS[$slug]['positions']),
                'city' => $city,
                'bio' => $this->pick(self::BIOS),
                'is_visible' => true,
                'created_at' => $this->ts($created),
                'updated_at' => $this->ts($created),
            ]);

            $this->playerSport[$userId] = $slug;
            $this->playerCity[$userId] = $city;
            $this->playersBySport[$slug][] = $userId;

            foreach ($this->sample([1, 2, 3, 4, 5, 6, 7], $this->between(2, 4)) as $day) {
                [$start, $end] = $day >= 6
                    ? $this->pick([['07:00:00', '11:00:00'], ['16:00:00', '20:00:00']])
                    : $this->pick([['18:00:00', '21:00:00'], ['17:30:00', '20:30:00'], ['06:00:00', '08:00:00']]);
                $availability[] = [
                    'player_profile_id' => $profileId,
                    'day_of_week' => $day,
                    'start_time' => $start,
                    'end_time' => $end,
                    'created_at' => $this->ts($created),
                    'updated_at' => $this->ts($created),
                ];
            }
        }
        $this->insertChunks('player_availability', $availability);
    }

    // ------------------------------------------------------------------ venues & courts

    private function seedVenuesAndCourts(): void
    {
        $owners = $this->usersByRole['venue_owner'];
        $demoOwner = $this->demo['venue_owner'];
        $kinds = ['Sports Complex', 'Arena', 'Court Center', 'Sports Club', 'Activity Hub'];
        $areas = ['Mỹ Khê', 'Hải Châu', 'Sơn Trà', 'Hòa Xuân', 'Thanh Khê', 'Ngũ Hành Sơn', 'Cầu Giấy', 'Thủ Đức', 'Bình Thạnh', 'Tân Bình'];

        // Demo owner gets three Da Nang venues that together cover every sport.
        $demoPlans = [['football', 'basketball'], ['badminton', 'tennis'], ['football', 'badminton', 'running']];

        $plans = [];
        foreach ($demoPlans as $sports) {
            $plans[] = ['owner' => $demoOwner, 'city' => 'Da Nang', 'sports' => $sports];
        }
        foreach ($owners as $ownerId) {
            if ($ownerId === $demoOwner) {
                continue;
            }
            $count = $this->chance(45) ? 2 : 1;
            for ($i = 0; $i < $count; $i++) {
                $pool = array_keys(self::SPORTS);
                $plans[] = ['owner' => $ownerId, 'city' => $this->pickCity(), 'sports' => $this->sample($pool, $this->between(1, 3))];
            }
        }

        $courtRows = [];
        foreach ($plans as $plan) {
            $cfg = self::CITIES[$plan['city']];
            $district = $this->pick($cfg['districts']);
            $name = $this->pick($areas) . ' ' . $this->pick($kinds);
            $lat = round($cfg['lat'] + $this->between(-300, 300) / 10000, 6);
            $lng = round($cfg['lng'] + $this->between(-300, 300) / 10000, 6);
            $created = $this->now->copy()->subDays($this->between(30, 300));

            $venueId = $this->insertGetId('venues', [
                'owner_id' => $plan['owner'],
                'name' => $name,
                'description' => 'Well-kept facilities with changing rooms, lighting and free parking.',
                'address' => $this->between(1, 280) . ' ' . $this->pick(['Nguyễn Văn Linh', 'Lê Duẩn', 'Trần Phú', 'Võ Nguyên Giáp', 'Điện Biên Phủ', 'Nguyễn Hữu Thọ']) . ', ' . $district,
                'city' => $plan['city'],
                'district' => $district,
                'latitude' => $lat,
                'longitude' => $lng,
                'phone' => Str::limit((string) $this->faker->phoneNumber(), 30, ''),
                'open_time' => '06:00:00',
                'close_time' => '22:00:00',
                'is_active' => true,
                'created_at' => $this->ts($created),
                'updated_at' => $this->ts($created),
            ]);
            $this->venues[$venueId] = ['id' => $venueId, 'owner_id' => $plan['owner'], 'name' => $name, 'city' => $plan['city'], 'district' => $district, 'lat' => $lat, 'lng' => $lng];

            foreach ($plan['sports'] as $slug) {
                $cfgSport = self::SPORTS[$slug];
                $n = $this->between(2, 3);
                for ($c = 1; $c <= $n; $c++) {
                    $price = (int) (round($this->between($cfgSport['price'][0], $cfgSport['price'][1]) / 10000) * 10000);
                    $courtRows[] = [
                        'venue_id' => $venueId,
                        'sport_id' => $this->sportIds[$slug],
                        'name' => $cfgSport['label'] . ' ' . ($slug === 'running' ? chr(64 + $c) : $c),
                        'surface_type' => $this->pick($cfgSport['surfaces']),
                        'has_lighting' => $this->chance(75),
                        'price_per_slot' => max($price, 30000),
                        'slot_duration_minutes' => 60,
                        'is_active' => true,
                        'created_at' => $this->ts($created),
                        'updated_at' => $this->ts($created),
                        '_slug' => $slug,
                        '_owner' => $plan['owner'],
                    ];
                }
            }
        }

        // Insert courts one by one to learn their ids (internal keys are stripped before insert).
        foreach ($courtRows as $row) {
            $meta = ['slug' => $row['_slug'], 'owner' => $row['_owner']];
            unset($row['_slug'], $row['_owner']);
            $id = $this->insertGetId('courts', $row);
            $this->courts[$id] = [
                'id' => $id, 'venue_id' => $row['venue_id'], 'owner_id' => $meta['owner'], 'slug' => $meta['slug'],
                'price' => (float) $row['price_per_slot'], 'open_h' => 6, 'close_h' => 22,
            ];
        }
    }

    // ------------------------------------------------------------------ bookings

    private function seedBookings(): void
    {
        $rows = [];
        $players = $this->usersByRole['player'];
        $demoPlayer = $this->demo['player'];
        $demoOwner = $this->demo['venue_owner'];
        $hours = [6, 7, 8, 9, 10, 15, 16, 17, 17, 18, 18, 18, 19, 19, 19, 20, 20];

        $add = function (array $court, int $userId, Carbon $date, int $hour, int $slots, string $status) use (&$rows): bool {
            if ($hour < $court['open_h'] || $hour + $slots > $court['close_h']) {
                return false;
            }
            $key = fn (int $h): string => $court['id'] . '|' . $date->toDateString() . '|' . $h;
            if ($status !== 'cancelled') {
                for ($h = $hour; $h < $hour + $slots; $h++) {
                    if (isset($this->usedSlots[$key($h)])) {
                        return false;
                    }
                }
                for ($h = $hour; $h < $hour + $slots; $h++) {
                    $this->usedSlots[$key($h)] = true;
                }
            }
            $created = $date->copy()->subDays($this->between(1, 6))->setTime($this->between(8, 20), 0);
            if ($created->gt($this->now)) {
                $created = $this->now->copy()->subHours($this->between(1, 48));
            }
            $rows[] = [
                'court_id' => $court['id'],
                'user_id' => $userId,
                'booking_date' => $date->toDateString(),
                'time_slot' => sprintf('%02d:00:00', $hour),
                'duration_slots' => $slots,
                'status' => $status,
                'total_price' => $court['price'] * $slots,
                'notes' => $this->chance(10) ? $this->pick(['Bring own ball', 'Birthday game', 'Company team-building']) : null,
                'created_at' => $this->ts($created),
                'updated_at' => $this->ts($created),
            ];
            return true;
        };

        $courts = array_values($this->courts);

        // Random history, today and near future.
        foreach ($courts as $court) {
            for ($d = 60; $d >= 1; $d--) {
                if ($this->chance(7)) {
                    $add($court, $this->pick($players), $this->today->copy()->subDays($d), $this->pick($hours), $this->chance(20) ? 2 : 1, $this->chance(10) ? 'cancelled' : 'completed');
                }
            }
            if ($this->chance(30)) {
                $add($court, $this->pick($players), $this->today->copy(), $this->pick($hours), 1, 'confirmed');
            }
            for ($d = 1; $d <= 14; $d++) {
                if ($this->chance(8)) {
                    $status = $this->weighted(['confirmed' => 85, 'pending' => 8, 'cancelled' => 7]);
                    $add($court, $this->pick($players), $this->today->copy()->addDays($d), $this->pick($hours), $this->chance(20) ? 2 : 1, $status);
                }
            }
        }

        // Guarantee a lively "today" for the demo owner (bookings + revenue on the dashboard).
        $ownerCourts = array_values(array_filter($courts, fn ($c) => $c['owner_id'] === $demoOwner));
        $todayCount = 0;
        for ($attempt = 0; $attempt < 200 && $todayCount < 8; $attempt++) {
            if ($add($this->pick($ownerCourts), $this->pick($players), $this->today->copy(), $this->pick($hours), 1, 'confirmed')) {
                $todayCount++;
            }
        }
        // ...and a couple of recent/pending ones.
        for ($attempt = 0; $attempt < 60; $attempt++) {
            $add($this->pick($ownerCourts), $this->pick($players), $this->today->copy()->addDays($this->between(1, 5)), $this->pick($hours), 1, $attempt % 3 === 0 ? 'pending' : 'confirmed');
        }

        // Demo player: history + upcoming bookings on football courts.
        $footballCourts = array_values(array_filter($courts, fn ($c) => $c['slug'] === 'football'));
        foreach ([[-12, 'completed'], [-5, 'completed'], [-2, 'cancelled'], [0, 'confirmed'], [2, 'confirmed'], [4, 'confirmed'], [7, 'pending']] as [$offset, $status]) {
            for ($attempt = 0; $attempt < 50; $attempt++) {
                if ($add($this->pick($footballCourts), $demoPlayer, $this->today->copy()->addDays($offset), $this->pick([17, 18, 19, 20]), 1, $status)) {
                    break;
                }
            }
        }

        $this->insertChunks('bookings', $rows);
    }

    // ------------------------------------------------------------------ teams

    private function seedTeams(): void
    {
        $demoPlayer = $this->demo['player'];
        $coachAndPlayers = $this->usersByRole['player'];
        $serial = 0;

        foreach (self::SPORTS as $slug => $cfg) {
            $pool = $this->playersBySport[$slug] ?? $coachAndPlayers;
            for ($t = 0; $t < 6; $t++) {
                $serial++;
                $isDemoCaptain = $slug === 'football' && $t === 0;
                $captain = $isDemoCaptain ? $demoPlayer : $this->pick(array_values(array_diff($pool, [$demoPlayer])));
                $city = $this->playerCity[$captain] ?? 'Da Nang';
                $name = self::CITIES[$city]['short'] . ' ' . self::MASCOTS[($serial * 3) % count(self::MASCOTS)] . ' ' . $cfg['suffix'];
                $created = $this->now->copy()->subDays($this->between(20, 200));

                $teamId = $this->insertGetId('teams', [
                    'name' => Str::limit($name, 100, ''),
                    'slug' => Str::slug($name) . '-' . $serial,
                    'sport_id' => $this->sportIds[$slug],
                    'captain_id' => $captain,
                    'description' => 'Friendly competitive team, open to new players.',
                    'logo_url' => null,
                    'city' => $city,
                    'is_active' => true,
                    'created_at' => $this->ts($created),
                    'updated_at' => $this->ts($created),
                ]);

                $candidates = array_values(array_diff($pool, [$captain]));
                $members = $this->sample($candidates, $this->between(5, 10));
                if ($slug === 'football' && $t === 1 && !in_array($demoPlayer, $members, true)) {
                    $members[] = $demoPlayer; // demo player is a plain member of a second team
                }

                $memberRows = [['team_id' => $teamId, 'user_id' => $captain, 'role' => 'captain', 'created_at' => $this->ts($created), 'updated_at' => $this->ts($created)]];
                foreach ($members as $uid) {
                    $memberRows[] = ['team_id' => $teamId, 'user_id' => $uid, 'role' => 'member', 'created_at' => $this->ts($created), 'updated_at' => $this->ts($created)];
                }
                $this->insertChunks('team_members', $memberRows);

                $roomId = $this->insertGetId('chat_rooms', [
                    'type' => 'team',
                    'name' => Str::limit($name, 150, ''),
                    'team_id' => $teamId,
                    'created_by' => $captain,
                    'created_at' => $this->ts($created),
                ]);
                $this->insertChunks('chat_room_members', array_map(
                    fn (array $m) => ['room_id' => $roomId, 'user_id' => $m['user_id'], 'joined_at' => $this->ts($created)],
                    $memberRows,
                ));

                $this->teams[$teamId] = ['id' => $teamId, 'sport' => $slug, 'captain_id' => $captain, 'name' => $name];
                $this->teamsBySport[$slug][] = $teamId;
            }
        }
    }

    // ------------------------------------------------------------------ tournaments

    /** @return array{0:int,1:int} */
    private function scorePair(string $slug): array
    {
        switch ($slug) {
            case 'football':
                return [$this->between(0, 4), $this->between(0, 4)];
            case 'basketball':
                do {
                    $a = $this->between(55, 98);
                    $b = $this->between(55, 98);
                } while ($a === $b);
                return [$a, $b];
            default: // badminton / tennis / running: sets or heats won, no draws
                return $this->chance(50) ? [2, $this->between(0, 1)] : [$this->between(0, 1), 2];
        }
    }

    private function seedTournaments(): void
    {
        $organizers = $this->usersByRole['organizer'];
        $demoOrg = $this->demo['organizer'];
        $others = array_values(array_diff($organizers, [$demoOrg]));
        $otherOrg = fn (int $i): int => $others[$i % count($others)];

        // [sport, format, status, organizer]
        $plan = [
            ['football', 'group_stage', 'ongoing', $demoOrg],
            ['badminton', 'single_elimination', 'open', $demoOrg],
            ['basketball', 'round_robin', 'open', $demoOrg],
            ['football', 'group_stage', 'completed', $demoOrg],
            ['tennis', 'round_robin', 'registration_closed', $demoOrg],
            ['running', 'round_robin', 'draft', $demoOrg],
            ['basketball', 'group_stage', 'ongoing', $otherOrg(0)],
            ['badminton', 'round_robin', 'completed', $otherOrg(1)],
            ['football', 'group_stage', 'open', $otherOrg(2)],
            ['tennis', 'round_robin', 'ongoing', $otherOrg(3)],
            ['basketball', 'single_elimination', 'completed', $otherOrg(4)],
            ['running', 'round_robin', 'cancelled', $otherOrg(5)],
        ];

        foreach ($plan as $i => [$slug, $format, $status, $organizerId]) {
            $city = $this->pickCity();
            [$start, $end, $deadline] = match ($status) {
                'ongoing' => [$this->today->copy()->subDays(7), $this->today->copy()->addDays(14), $this->today->copy()->subDays(14)],
                'completed' => [$this->today->copy()->subDays(60), $this->today->copy()->subDays(40), $this->today->copy()->subDays(70)],
                'registration_closed' => [$this->today->copy()->addDays(5), $this->today->copy()->addDays(25), $this->today->copy()->subDays(2)],
                'open' => [$this->today->copy()->addDays(20), $this->today->copy()->addDays(35), $this->today->copy()->addDays(10)],
                'draft' => [$this->today->copy()->addDays(45), $this->today->copy()->addDays(60), $this->today->copy()->addDays(35)],
                default => [$this->today->copy()->addDays(15), $this->today->copy()->addDays(30), $this->today->copy()->addDays(8)],
            };
            $name = self::CITIES[$city]['short'] . ' ' . self::SPORTS[$slug]['name'] . ' ' . $this->pick(['Open', 'Cup', 'League', 'Challenge']) . ' ' . $this->today->year;
            $created = $this->now->copy()->subDays($this->between(30, 90));

            $tournamentId = $this->insertGetId('tournaments', [
                'name' => $name,
                'slug' => Str::slug($name) . '-' . ($i + 1),
                'sport_id' => $this->sportIds[$slug],
                'organizer_id' => $organizerId,
                'format' => $format,
                'status' => $status,
                'description' => 'Community tournament open to registered SportHub teams.',
                'city' => $city,
                'max_teams' => 8,
                'min_teams' => 4,
                'registration_deadline' => $deadline->toDateString(),
                'start_date' => $start->toDateString(),
                'end_date' => $end->toDateString(),
                'entry_fee' => $this->pick([0, 100000, 200000, 300000]),
                'prize_description' => $this->pick(['Trophy + medals', 'Cash prize 5,000,000 VND', 'Trophy and sponsor vouchers']),
                'created_at' => $this->ts($created),
                'updated_at' => $this->ts($created),
            ]);
            $this->tournaments[$tournamentId] = ['id' => $tournamentId, 'organizer_id' => $organizerId, 'status' => $status, 'name' => $name];

            $teamIds = $this->teamsBySport[$slug];
            $this->seedRegistrations($tournamentId, $slug, $format, $status, $organizerId, $teamIds, $start, $created);
        }
    }

    /** @param int[] $teamIds */
    private function seedRegistrations(int $tournamentId, string $slug, string $format, string $status, int $organizerId, array $teamIds, Carbon $start, Carbon $created): void
    {
        $approved = [];
        $registrations = []; // [team_id, status]

        switch ($status) {
            case 'open':
                foreach ($teamIds as $k => $tid) {
                    if ($k < 2) { $registrations[] = [$tid, 'approved']; $approved[] = $tid; }
                    elseif ($k < 5) { $registrations[] = [$tid, 'pending']; }
                }
                break;
            case 'registration_closed':
                foreach ($teamIds as $k => $tid) {
                    if ($k < 4) { $registrations[] = [$tid, 'approved']; $approved[] = $tid; }
                    elseif ($k === 4) { $registrations[] = [$tid, 'rejected']; }
                    else { $registrations[] = [$tid, 'pending']; }
                }
                break;
            case 'ongoing':
            case 'completed':
                $limit = $format === 'single_elimination' ? 4 : 6;
                foreach ($teamIds as $k => $tid) {
                    if ($k < $limit) { $registrations[] = [$tid, 'approved']; $approved[] = $tid; }
                    else { $registrations[] = [$tid, 'rejected']; }
                }
                break;
            default: // draft, cancelled: nothing registered
                break;
        }

        $rows = [];
        foreach ($registrations as [$teamId, $regStatus]) {
            $reviewed = $regStatus !== 'pending';
            $rows[] = [
                'tournament_id' => $tournamentId,
                'team_id' => $teamId,
                'status' => $regStatus,
                'approved_by' => $reviewed ? $organizerId : null,
                'approved_at' => $reviewed ? $this->ts($created->copy()->addDays($this->between(1, 10))) : null,
                'created_at' => $this->ts($created->copy()->addDays(1)),
                'updated_at' => $this->ts($created->copy()->addDays(1)),
            ];
            if ($regStatus === 'pending') {
                $captain = $this->teams[$teamId]['captain_id'];
                $this->notify($organizerId, 'tournament_registration', 'New team registration', $this->teams[$teamId]['name'] . ' wants to join ' . $this->tournaments[$tournamentId]['name'], ['deep_link' => '/tournaments/' . $tournamentId, 'tournament_id' => $tournamentId, 'team_id' => $teamId, 'captain_id' => $captain]);
            }
        }
        if ($rows) {
            $this->insertChunks('tournament_teams', $rows);
        }

        if (!in_array($status, ['ongoing', 'completed'], true) || count($approved) < 2) {
            return;
        }

        // Fixtures. Court is left NULL so the court/date/slot unique index can never collide.
        $pairs = []; // [group_id|null, home, away]
        if ($format === 'group_stage') {
            foreach (array_chunk($approved, 3) as $g => $groupTeams) {
                $groupId = $this->insertGetId('tournament_groups', [
                    'tournament_id' => $tournamentId,
                    'name' => 'Group ' . chr(65 + $g),
                    'created_at' => $this->ts($created),
                    'updated_at' => $this->ts($created),
                ]);
                $this->insertChunks('group_teams', array_map(fn ($tid) => ['group_id' => $groupId, 'team_id' => $tid], $groupTeams));
                for ($a = 0; $a < count($groupTeams); $a++) {
                    for ($b = $a + 1; $b < count($groupTeams); $b++) {
                        $pairs[] = [$groupId, $groupTeams[$a], $groupTeams[$b]];
                    }
                }
            }
        } elseif ($format === 'single_elimination') {
            [$a, $b, $c, $d] = $approved;
            $pairs = [[null, $a, $d], [null, $b, $c], [null, $a, $b]]; // two semis + a final
        } else {
            for ($a = 0; $a < count($approved); $a++) {
                for ($b = $a + 1; $b < count($approved); $b++) {
                    $pairs[] = [null, $approved[$a], $approved[$b]];
                }
            }
        }

        $matchRows = [];
        foreach ($pairs as $k => [$groupId, $home, $away]) {
            $date = $start->copy()->addDays(intdiv($k, 2));
            $done = $status === 'completed' || $date->lt($this->today);
            [$hs, $as] = $done ? $this->scorePair($slug) : [null, null];
            $matchRows[] = [
                'tournament_id' => $tournamentId,
                'group_id' => $groupId,
                'home_team_id' => $home,
                'away_team_id' => $away,
                'court_id' => null,
                'match_date' => $date->toDateString(),
                'time_slot' => $k % 2 === 0 ? '09:00:00' : '15:00:00',
                'home_score' => $hs,
                'away_score' => $as,
                'status' => $done ? 'completed' : 'scheduled',
                'created_at' => $this->ts($created),
                'updated_at' => $this->ts($created),
            ];
        }
        $this->insertChunks('tournament_matches', $matchRows);
    }

    // ------------------------------------------------------------------ pickup matches + chat

    private function seedPickupMatches(): void
    {
        $demoPlayer = $this->demo['player'];
        $allPlayers = $this->usersByRole['player'];
        $venues = array_values($this->venues);
        $total = 70;

        for ($i = 0; $i < $total; $i++) {
            // Layout: 0 = demo hosts (upcoming), 1-3 = demo joins (upcoming), 4-5 = demo played (completed), rest mixed.
            if ($i === 0) { $kind = 'open'; }
            elseif ($i <= 3) { $kind = 'open'; }
            elseif ($i <= 5) { $kind = 'completed'; }
            else { $kind = $this->weighted(['completed' => 24, 'open' => 36, 'full' => 6, 'cancelled' => 4]); }

            $slug = $i <= 5 ? 'football' : $this->weighted(self::SPORT_WEIGHTS);
            $cfg = self::SPORTS[$slug];
            $pool = $this->playersBySport[$slug] ?? $allPlayers;
            $host = $i === 0 ? $demoPlayer : $this->pick(array_values(array_diff($pool, [$demoPlayer])));
            $venue = $this->pick($venues);

            $date = match ($kind) {
                'completed' => $this->today->copy()->subDays($this->between(1, 40)),
                'cancelled' => $this->today->copy()->addDays($this->between(-10, 10)),
                default => $this->today->copy()->addDays($i === 0 ? 1 : $this->between(0, 21)),
            };
            $timeSlot = $this->pick(['07:00:00', '17:30:00', '18:00:00', '19:00:00', '20:00:00']);
            $max = max(2, $this->between($cfg['max'][0], $cfg['max'][1]));
            $createdAt = $kind === 'completed'
                ? $date->copy()->subDays($this->between(3, 10))
                : $this->now->copy()->subDays($this->between(1, 7));
            $title = $this->pick([
                'Friendly ' . $cfg['name'] . ' game', 'Evening ' . $cfg['name'] . ' session',
                $cfg['name'] . ' meetup - ' . $venue['district'], 'Casual ' . $cfg['name'] . ', all levels welcome',
            ]);

            $roomId = $this->insertGetId('chat_rooms', [
                'type' => 'team', // chat_rooms.type only admits direct/team/tournament; match rooms carry no team_id
                'name' => Str::limit($title, 150, ''),
                'team_id' => null,
                'tournament_id' => null,
                'created_by' => $host,
                'created_at' => $this->ts($createdAt),
            ]);

            $matchId = $this->insertGetId('pickup_matches', [
                'host_id' => $host,
                'sport_id' => $this->sportIds[$slug],
                'title' => Str::limit($title, 150, ''),
                'description' => $this->pick(['Bring water and good vibes.', 'Teams are balanced on the day.', 'Split costs for the court evenly.']),
                'area' => $venue['district'],
                'location_detail' => $venue['name'],
                'latitude' => $venue['lat'],
                'longitude' => $venue['lng'],
                'match_date' => $date->toDateString(),
                'time_slot' => $timeSlot,
                'duration_minutes' => $cfg['duration'],
                'max_players' => $max,
                'skill_level' => $this->weighted(self::SKILL_WEIGHTS),
                'status' => $kind,
                'chat_room_id' => $roomId,
                'created_at' => $this->ts($createdAt),
                'updated_at' => $this->ts($createdAt),
            ]);

            // Participants: host + others from the same sport pool.
            $targetJoined = match ($kind) {
                'full' => $max,
                'completed' => max(2, (int) ceil($max * $this->between(60, 100) / 100)),
                default => $this->between(1, max(1, $max - 1)),
            };
            if ($i === 0) {
                $targetJoined = min($max, max(4, $targetJoined));
            }
            $others = array_values(array_diff($pool, [$host, $demoPlayer]));
            if (count($others) < $targetJoined) {
                $others = array_values(array_diff($allPlayers, [$host, $demoPlayer]));
            }
            $participants = array_merge([$host], $this->sample($others, $targetJoined - 1));
            if ($i >= 1 && $i <= 5 && !in_array($demoPlayer, $participants, true)) {
                $participants[] = $demoPlayer; // demo player joined these (and never exceeds max by more than 1)
                if (count($participants) > $max) {
                    array_splice($participants, 1, 1);
                }
            }
            $participants = array_values(array_unique($participants));

            $playerRows = [];
            foreach ($participants as $k => $uid) {
                $joinedAt = $k === 0 ? $createdAt : $createdAt->copy()->addHours($this->between(1, 96));
                if ($joinedAt->gt($this->now)) {
                    $joinedAt = $this->now->copy()->subMinutes($this->between(5, 600));
                }
                $playerRows[] = [
                    'match_id' => $matchId,
                    'user_id' => $uid,
                    'status' => 'joined',
                    'attended' => $kind === 'completed' && ($uid === $host || $uid === $demoPlayer || $this->chance(90)),
                    'joined_at' => $this->ts($joinedAt),
                ];
            }
            if ($kind === 'open' && $this->chance(15)) {
                $leaver = $this->pick($others);
                if (!in_array($leaver, $participants, true)) {
                    $playerRows[] = ['match_id' => $matchId, 'user_id' => $leaver, 'status' => 'left', 'attended' => false, 'joined_at' => $this->ts($createdAt->copy()->addHours(2))];
                }
            }
            $this->insertChunks('match_players', $playerRows);
            $this->insertChunks('chat_room_members', array_map(
                fn (int $uid) => ['room_id' => $roomId, 'user_id' => $uid, 'joined_at' => $this->ts($createdAt)],
                $participants,
            ));

            // Host notifications that mirror what the live "join" trigger produces.
            if (in_array($kind, ['open', 'full'], true)) {
                foreach (array_slice($participants, 1, 2) as $joiner) {
                    $this->notify($host, 'match_joined', 'New player joined your match', $this->userName[$joiner] . ' joined "' . $title . '"', ['deep_link' => '/matches/' . $matchId, 'match_id' => $matchId, 'joiner_id' => $joiner]);
                }
            }

            // Chat history.
            if ($i === 0 || $this->chance(60)) {
                $messages = [];
                $count = $this->between(3, 8);
                for ($m = 0; $m < $count; $m++) {
                    $at = $createdAt->copy()->addHours($m * 3 + $this->between(1, 3));
                    if ($at->gt($this->now)) {
                        $at = $this->now->copy()->subMinutes(($count - $m) * 7);
                    }
                    $messages[] = [
                        'room_id' => $roomId,
                        'sender_id' => $this->pick($participants),
                        'content' => $this->pick(self::CHAT_LINES),
                        'message_type' => 'text',
                        'created_at' => $this->ts($at),
                    ];
                }
                $this->insertChunks('chat_messages', $messages);
            }

            // Peer ratings for finished matches (feeds smart-match reputation).
            if ($kind === 'completed' && count($participants) >= 3) {
                $ratings = [];
                foreach ($this->sample($participants, min(3, count($participants))) as $rater) {
                    foreach ($this->sample(array_values(array_diff($participants, [$rater])), 2) as $rated) {
                        $ratings[] = [
                            'match_id' => $matchId,
                            'rater_id' => $rater,
                            'rated_user_id' => $rated,
                            'skill_score' => $this->between(2, 5),
                            'punctuality_score' => $this->between(3, 5),
                            'comment' => $this->chance(30) ? $this->pick(['Great teammate!', 'Very fair play.', 'Would play again.']) : null,
                            'created_at' => $this->ts($date->copy()->addDay()),
                        ];
                    }
                }
                $this->insertChunks('pickup_ratings', $ratings);
            }
        }
    }

    // ------------------------------------------------------------------ notifications

    private function seedNotifications(): void
    {
        $now = $this->now;
        $this->notify($this->demo['admin'], 'system', 'Welcome to SportHub admin', 'Manage users, roles and platform settings from the Users page.', ['deep_link' => '/admin/users'], $now->copy()->subDays(2), false);
        $this->notify($this->demo['player'], 'booking_confirmed', 'Booking confirmed', 'Your football court booking is confirmed.', ['deep_link' => '/bookings'], $now->copy()->subHours(5), false);
        $this->notify($this->demo['venue_owner'], 'booking_confirmed', 'New booking received', 'A player just booked one of your courts for today.', ['deep_link' => '/venues'], $now->copy()->subHours(3), false);
        $this->notify($this->demo['coach'], 'system', 'Scouting is ready', 'Browse players who opted in to scouting.', ['deep_link' => '/'], $now->copy()->subDays(1), false);

        usort($this->notificationRows, fn ($a, $b) => strcmp($a['created_at'], $b['created_at']));
        $this->insertChunks('notifications', $this->notificationRows);
    }
}
