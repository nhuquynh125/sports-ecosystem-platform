<?php
namespace App\Http\Resources\SportIQ;

use Illuminate\Http\Resources\Json\JsonResource;

class WorkoutResource extends JsonResource
{
    public function toArray($request): array
    {
        return [
            'id'               => $this->id,
            'user_id'          => $this->user_id,
            'sport_id'         => $this->sport_id,
            'sport'            => $this->whenLoaded('sport', fn () => [
                'id' => $this->sport->id, 'name' => $this->sport->name, 'slug' => $this->sport->slug,
            ]),
            'workout_date'     => $this->workout_date?->toDateString(),
            'workout_type'     => $this->workout_type,
            'duration_minutes' => $this->duration_minutes,
            'distance_km'      => $this->distance_km,
            'pace_min_per_km'  => $this->pace_min_per_km,
            'calories'         => $this->calories,
            'avg_heart_rate'   => $this->avg_heart_rate,
            'notes'            => $this->notes,
            'created_at'       => $this->created_at?->toIso8601String(),
            'updated_at'       => $this->updated_at?->toIso8601String(),
        ];
    }
}
