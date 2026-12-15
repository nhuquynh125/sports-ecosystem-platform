<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class TrainingPlan extends Model
{
    public const STATUSES = ['active', 'completed', 'paused', 'archived'];

    protected $fillable = [
        'user_id',
        'sport_id',
        'goal_id',
        'goal_description',
        'start_date',
        'end_date',
        'total_weeks',
        'ai_explanation',
        'status',
    ];

    protected $casts = [
        'start_date'  => 'date',
        'end_date'    => 'date',
        'total_weeks' => 'integer',
    ];

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function sport(): BelongsTo
    {
        return $this->belongsTo(Sport::class);
    }

    public function goal(): BelongsTo
    {
        return $this->belongsTo(Goal::class);
    }

    public function details(): HasMany
    {
        return $this->hasMany(TrainingPlanDetail::class, 'training_plan_id')
            ->orderBy('week_number')
            ->orderBy('day_of_week');
    }
}
