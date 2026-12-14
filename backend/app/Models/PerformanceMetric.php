<?php
namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class PerformanceMetric extends Model {
    /** Table only has updated_at. */
    public const CREATED_AT = null;

    protected $fillable = [
        'user_id', 'sport_id', 'matches_played', 'wins', 'goals_or_points',
        'avg_pace_min_per_km', 'weekly_distance_km', 'elo_rating',
    ];

    protected $casts = [
        'matches_played'      => 'integer',
        'wins'                => 'integer',
        'goals_or_points'     => 'integer',
        'avg_pace_min_per_km' => 'float',
        'weekly_distance_km'  => 'float',
        'elo_rating'          => 'integer',
        'updated_at'          => 'datetime',
    ];

    public function user() { return $this->belongsTo(User::class); }
    public function sport() { return $this->belongsTo(Sport::class); }
}
