<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class Goal extends Model
{
    public const METRICS = ['distance_km', 'target_pace', 'weekly_sessions', 'target_time_min'];

    public const STATUSES = ['active', 'completed', 'expired'];

    /** For these metrics a *smaller* current value is better (reached when current <= target). */
    public const LOWER_IS_BETTER = ['target_pace'];

    protected $fillable = [
        'user_id', 'sport_id', 'title', 'target_metric',
        'current_value', 'target_value', 'deadline', 'status',
    ];

    protected $casts = [
        'current_value' => 'float',
        'target_value' => 'float',
        'deadline' => 'date',
    ];

    public function user()
    {
        return $this->belongsTo(User::class);
    }

    public function sport()
    {
        return $this->belongsTo(Sport::class);
    }
}
