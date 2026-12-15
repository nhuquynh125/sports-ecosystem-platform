<?php

namespace App\Models\Fm;

use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ClubPlayer extends Model
{
    protected $table = 'club_players';

    protected $fillable = [
        'club_id', 'user_id', 'name', 'jersey_number', 'position',
        'pace', 'shooting', 'passing', 'defending', 'physical', 'overall_rating',
    ];

    protected $casts = [
        'jersey_number' => 'integer',
        'pace' => 'integer',
        'shooting' => 'integer',
        'passing' => 'integer',
        'defending' => 'integer',
        'physical' => 'integer',
        'overall_rating' => 'integer',
    ];

    /** pace, shooting, passing, defending, physical weights per position (each row sums to 1.0) */
    private const WEIGHTS = [
        'GK'  => [0.10, 0.10, 0.15, 0.45, 0.20],
        'CB'  => [0.10, 0.10, 0.10, 0.45, 0.25],
        'LB'  => [0.25, 0.10, 0.20, 0.30, 0.15],
        'RB'  => [0.25, 0.10, 0.20, 0.30, 0.15],
        'CDM' => [0.10, 0.15, 0.25, 0.30, 0.20],
        'CM'  => [0.15, 0.15, 0.30, 0.20, 0.20],
        'CAM' => [0.20, 0.25, 0.30, 0.05, 0.20],
        'LW'  => [0.30, 0.25, 0.25, 0.10, 0.10],
        'RW'  => [0.30, 0.25, 0.25, 0.10, 0.10],
        'ST'  => [0.25, 0.40, 0.15, 0.05, 0.15],
    ];

    protected static function booted(): void
    {
        // overall_rating is always derived, never trusted from the client.
        static::saving(function (ClubPlayer $p) {
            $p->overall_rating = self::computeOverall(
                $p->position, $p->pace, $p->shooting, $p->passing, $p->defending, $p->physical
            );
        });
    }

    public static function computeOverall(string $position, int $pac, int $sho, int $pas, int $def, int $phy): int
    {
        $w = self::WEIGHTS[$position] ?? self::WEIGHTS['CM'];
        $score = $pac * $w[0] + $sho * $w[1] + $pas * $w[2] + $def * $w[3] + $phy * $w[4];

        return max(1, min(99, (int) round($score)));
    }

    public function club(): BelongsTo
    {
        return $this->belongsTo(Club::class);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
