<?php
namespace App\Http\Resources\SportIQ;

use Illuminate\Http\Resources\Json\JsonResource;

class PerformanceMetricResource extends JsonResource
{
    public function toArray($request): array
    {
        return [
            'id'                  => $this->id,
            'user_id'             => $this->user_id,
            'sport_id'            => $this->sport_id, // null = overall across all sports
            'sport'               => $this->whenLoaded('sport', fn () => $this->sport ? [
                'id' => $this->sport->id, 'name' => $this->sport->name, 'slug' => $this->sport->slug,
            ] : null),
            'matches_played'      => $this->matches_played,
            'wins'                => $this->wins,
            'goals_or_points'     => $this->goals_or_points,
            'avg_pace_min_per_km' => $this->avg_pace_min_per_km,
            'weekly_distance_km'  => $this->weekly_distance_km,
            'elo_rating'          => $this->elo_rating,
            'updated_at'          => $this->updated_at?->toIso8601String(),
        ];
    }
}
