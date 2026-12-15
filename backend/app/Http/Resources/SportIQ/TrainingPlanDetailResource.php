<?php

namespace App\Http\Resources\SportIQ;

use Illuminate\Http\Resources\Json\JsonResource;

class TrainingPlanDetailResource extends JsonResource
{
    public function toArray($request): array
    {
        return [
            'id'                  => $this->id,
            'training_plan_id'    => $this->training_plan_id,
            'week_number'         => $this->week_number,
            'day_of_week'         => $this->day_of_week,
            'session_type'        => $this->session_type,
            'target_distance_km'  => $this->target_distance_km,
            'target_duration_min' => $this->target_duration_min,
            'target_pace'         => $this->target_pace,
            'instructions'        => $this->instructions,
            'is_completed'        => (bool) $this->is_completed,
            'completed_at'        => $this->completed_at?->toIso8601String(),
            'workout_id'          => $this->workout_id,
        ];
    }
}
