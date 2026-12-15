<?php

namespace App\Models\Fm;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class Lineup extends Model
{
    protected $table = 'lineups';

    protected $fillable = ['club_id', 'name', 'formation', 'slots', 'is_active'];

    protected $casts = [
        'slots' => 'array',
        'is_active' => 'boolean',
    ];

    public function club(): BelongsTo
    {
        return $this->belongsTo(Club::class);
    }
}
