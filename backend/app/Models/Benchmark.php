<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class Benchmark extends Model
{
    protected $fillable = ['sport_id', 'metric_name', 'mean_value', 'std_dev', 'weight', 'lower_is_better'];

    protected $casts = ['mean_value' => 'float', 'std_dev' => 'float', 'weight' => 'float', 'lower_is_better' => 'boolean'];

    public function sport()
    {
        return $this->belongsTo(Sport::class);
    }
}
