<?php

namespace Database\Seeders;

use App\Models\Fm\Club;
use App\Models\Fm\ClubPlayer;
use App\Models\User;
use App\Support\Fm\Formations;
use App\Support\Fm\RatingGenerator;
use Illuminate\Database\Seeder;

class FootballManagerSeeder extends Seeder
{
    /** 18 players per club: covers 4-3-3, 4-4-2 and 3-5-2 with bench depth. */
    private const SQUAD = [
        'GK', 'GK',
        'CB', 'CB', 'CB', 'LB', 'RB',
        'CDM', 'CDM', 'CM', 'CM', 'CAM',
        'LW', 'LW', 'RW', 'RW',
        'ST', 'ST',
    ];

    private const LAST = ['Nguyen', 'Tran', 'Le', 'Pham', 'Hoang', 'Vu', 'Dang', 'Bui', 'Do', 'Ngo', 'Duong', 'Ly'];
    private const FIRST = [
        'Minh', 'Quang', 'Hung', 'Tuan', 'Nam', 'Long', 'Khoa', 'Dat', 'Phuc',
        'Bao', 'Huy', 'Thanh', 'Kien', 'Son', 'Trung', 'Vinh', 'Duc', 'Tai',
    ];

    public function run(): void
    {
        $clubs = [
            ['Da Nang Dragons',   'DND', '4-3-3', 'possession', 'owner@sporthub.local'],
            ['Hue Imperial FC',   'HUE', '4-4-2', 'balanced',   'coach@sporthub.local'],
            ['Saigon Phoenix',    'SGP', '3-5-2', 'counter',    'player@sporthub.local'],
            ['Hanoi Thunder',     'HNT', '4-3-3', 'pressing',   'organizer@sporthub.local'],
        ];

        $n = 0;
        foreach ($clubs as [$name, $short, $formation, $style, $email]) {
            $club = Club::updateOrCreate(
                ['name' => $name],
                [
                    'owner_id' => $this->owner($email)->id,
                    'short_name' => $short,
                    'formation' => $formation,
                    'tactical_style' => $style,
                ]
            );

            if ($club->players()->exists()) {
                $n += count(self::SQUAD);
                continue; // already seeded: keep re-runs idempotent
            }

            $numbers = [1, 13, 4, 5, 15, 3, 2, 6, 8, 10, 7, 9, 11, 17, 14, 16, 19, 18];
            foreach (self::SQUAD as $i => $position) {
                $playerName = self::FIRST[($n * 5 + intdiv($n, 12)) % 18] . ' ' . self::LAST[$n % 12];
                ClubPlayer::create([
                    'club_id' => $club->id,
                    'name' => $playerName,
                    'jersey_number' => $numbers[$i],
                    'position' => $position,
                ] + RatingGenerator::forPosition($position, 1000 + $n));
                $n++;
            }

            $club->lineups()->create([
                'name' => 'Matchday XI',
                'formation' => $formation,
                'slots' => Formations::autoFill($club->players()->get(), $formation),
                'is_active' => true,
            ]);
        }
    }

    private function owner(string $email): User
    {
        return User::where('email', $email)->first()
            ?? User::query()->orderBy('id')->first()
            ?? User::factory()->create();
    }
}
