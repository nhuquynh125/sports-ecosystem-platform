<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class Workout extends Model
{
    public const TYPES = ['easy', 'long', 'interval', 'strength', 'match'];

    /** Run-like sessions: the only ones whose duration/distance is a meaningful pace. */
    public const PACE_TYPES = ['easy', 'long', 'interval'];

    protected $fillable = [
        'user_id', 'sport_id', 'workout_date', 'workout_type', 'duration_minutes',
        'distance_km', 'calories', 'avg_heart_rate', 'notes',
    ];

    protected $casts = [
        'workout_date' => 'date',
        'duration_minutes' => 'integer',
        'distance_km' => 'float',
        'calories' => 'integer',
        'avg_heart_rate' => 'integer',
    ];

    public function user()
    {
        return $this->belongsTo(User::class);
    }

    public function sport()
    {
        return $this->belongsTo(Sport::class);
    }

    /** min/km for this single workout, or null when there is no distance. */
    public function getPaceMinPerKmAttribute(): ?float
    {
        if (! $this->distance_km || $this->distance_km <= 0 || ! $this->duration_minutes) {
            return null;
        }

        return round($this->duration_minutes / $this->distance_km, 2);
    }
}
