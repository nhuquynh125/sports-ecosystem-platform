<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class ScoutingReport extends Model
{
    protected $fillable = [
        'athlete_profile_id', 'overall_score', 'percentile_breakdown',
        'strengths', 'weaknesses', 'recommended_sports',
    ];

    protected $casts = [
        'overall_score' => 'float', 'percentile_breakdown' => 'array',
        'strengths' => 'array', 'weaknesses' => 'array', 'recommended_sports' => 'array',
    ];

    public function athleteProfile()
    {
        return $this->belongsTo(AthleteProfile::class);
    }
}
