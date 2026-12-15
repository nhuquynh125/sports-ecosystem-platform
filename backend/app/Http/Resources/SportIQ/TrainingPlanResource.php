<?php

namespace App\Http\Resources\SportIQ;

use Illuminate\Http\Resources\Json\JsonResource;

class TrainingPlanResource extends JsonResource
{
    public function toArray($request): array
    {
        $details = $this->whenLoaded('details', fn () => $this->details);
        $activeDetails = $details ? $details->where('session_type', '!=', 'rest') : collect();
        $totalSessions = $activeDetails->count();
        $completedSessions = $activeDetails->where('is_completed', true)->count();
        $progressPct = $totalSessions > 0 ? round(($completedSessions / $totalSessions) * 100, 1) : 0.0;

        return [
            'id'                 => $this->id,
            'user_id'            => $this->user_id,
            'sport_id'           => $this->sport_id,
            'goal_id'            => $this->goal_id,
            'sport'              => $this->whenLoaded('sport', fn () => [
                'id'   => $this->sport->id,
                'name' => $this->sport->name,
                'slug' => $this->sport->slug,
            ]),
            'goal'               => $this->whenLoaded('goal', fn () => $this->goal ? (new GoalResource($this->goal))->resolve() : null),
            'goal_description'   => $this->goal_description,
            'start_date'         => $this->start_date?->toDateString(),
            'end_date'           => $this->end_date?->toDateString(),
            'total_weeks'        => $this->total_weeks,
            'ai_explanation'     => $this->ai_explanation,
            'status'             => $this->status,
            'completed_sessions' => $completedSessions,
            'total_sessions'     => $totalSessions,
            'progress_pct'       => $progressPct,
            'details'            => $this->whenLoaded('details', fn () => TrainingPlanDetailResource::collection($this->details)->resolve()),
            'created_at'         => $this->created_at?->toIso8601String(),
            'updated_at'         => $this->updated_at?->toIso8601String(),
        ];
    }
}
