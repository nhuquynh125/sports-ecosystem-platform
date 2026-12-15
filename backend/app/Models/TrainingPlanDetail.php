<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class TrainingPlanDetail extends Model
{
    public const SESSION_TYPES = ['easy', 'long', 'interval', 'rest'];

    protected $fillable = [
        'training_plan_id',
        'week_number',
        'day_of_week',
        'session_type',
        'target_distance_km',
        'target_duration_min',
        'target_pace',
        'instructions',
        'is_completed',
        'completed_at',
        'workout_id',
    ];

    protected $casts = [
        'week_number'         => 'integer',
        'day_of_week'         => 'integer',
        'target_distance_km'  => 'float',
        'target_duration_min' => 'integer',
        'target_pace'         => 'float',
        'is_completed'        => 'boolean',
        'completed_at'        => 'datetime',
    ];

    public function plan(): BelongsTo
    {
        return $this->belongsTo(TrainingPlan::class, 'training_plan_id');
    }

    public function workout(): BelongsTo
    {
        return $this->belongsTo(Workout::class, 'workout_id');
    }
}
