<?php

namespace App\Support\Fm;

/**
 * Deterministic attribute generator: same (position, seed) always yields the same stats.
 * Used by the seeder and by "import from SportArena team".
 */
class RatingGenerator
{
    // pace, shooting, passing, defending, physical offsets from the player's base level
    private const PROFILE = [
        'GK'  => [-20, -35, -10,   5,  -5],
        'CB'  => [ -8, -25,  -8,  12,   8],
        'LB'  => [  6, -12,   0,   5,   0],
        'RB'  => [  6, -12,   0,   5,   0],
        'CDM' => [ -5, -12,   3,  10,   6],
        'CM'  => [  0,  -3,   8,   0,   0],
        'CAM' => [  2,   6,  10, -20,  -8],
        'LW'  => [ 10,   3,   3, -22, -12],
        'RW'  => [ 10,   3,   3, -22, -12],
        'ST'  => [  4,  12,  -5, -28,   2],
    ];

    /** @return array{pace:int,shooting:int,passing:int,defending:int,physical:int} */
    public static function forPosition(string $position, int $seed): array
    {
        $profile = self::PROFILE[$position] ?? self::PROFILE['CM'];
        $base = self::rnd($seed, 0, 58, 82);

        $stats = [];
        foreach (['pace', 'shooting', 'passing', 'defending', 'physical'] as $i => $key) {
            $value = $base + $profile[$i] + self::rnd($seed, $i + 1, -6, 6);
            $stats[$key] = max(20, min(97, $value));
        }

        return $stats;
    }

    private static function rnd(int $seed, int $i, int $min, int $max): int
    {
        return $min + (crc32($seed . ':' . $i) % ($max - $min + 1));
    }
}
