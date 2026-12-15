<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class Watchlist extends Model
{
    protected $fillable = ['coach_id', 'athlete_profile_id', 'notes'];

    public function coach()
    {
        return $this->belongsTo(User::class, 'coach_id');
    }

    public function athleteProfile()
    {
        return $this->belongsTo(AthleteProfile::class);
    }
}
