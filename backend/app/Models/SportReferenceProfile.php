<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class SportReferenceProfile extends Model
{
    protected $fillable = [
        'sport_id', 'height_cm', 'weight_kg', 'sprint_100m_sec', 'run_5km_min',
        'vertical_jump_cm', 'agility_sec', 'endurance_level',
    ];

    protected $casts = [
        'height_cm' => 'float', 'weight_kg' => 'float', 'sprint_100m_sec' => 'float',
        'run_5km_min' => 'float', 'vertical_jump_cm' => 'float', 'agility_sec' => 'float',
        'endurance_level' => 'float',
    ];

    public function sport()
    {
        return $this->belongsTo(Sport::class);
    }
}
