<?php

namespace App\Models\Fm;

use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Club extends Model
{
    protected $table = 'clubs';

    protected $fillable = ['owner_id', 'name', 'short_name', 'formation', 'tactical_style'];

    public function owner(): BelongsTo
    {
        return $this->belongsTo(User::class, 'owner_id');
    }

    public function players(): HasMany
    {
        return $this->hasMany(ClubPlayer::class)->orderBy('jersey_number');
    }

    public function lineups(): HasMany
    {
        return $this->hasMany(Lineup::class)->latest('id');
    }
}
