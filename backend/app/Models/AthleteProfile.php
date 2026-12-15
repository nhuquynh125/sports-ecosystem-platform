<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class AthleteProfile extends Model
{
    protected $fillable = [
        'user_id', 'age', 'gender', 'height_cm', 'weight_kg', 'sprint_100m_sec',
        'run_5km_min', 'vertical_jump_cm', 'agility_sec', 'endurance_level',
    ];

    protected $casts = [
        'age' => 'integer', 'height_cm' => 'float', 'weight_kg' => 'float',
        'sprint_100m_sec' => 'float', 'run_5km_min' => 'float', 'vertical_jump_cm' => 'float',
        'agility_sec' => 'float', 'endurance_level' => 'integer',
    ];

    public function user()
    {
        return $this->belongsTo(User::class);
    }

    public function reports()
    {
        return $this->hasMany(ScoutingReport::class);
    }

    public function latestReport()
    {
        return $this->hasOne(ScoutingReport::class)->latestOfMany();
    }

    public function watchlists()
    {
        return $this->hasMany(Watchlist::class);
    }
}
