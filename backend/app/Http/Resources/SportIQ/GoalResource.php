<?php
namespace App\Http\Resources\SportIQ;

use App\Models\Goal;
use Illuminate\Http\Resources\Json\JsonResource;

class GoalResource extends JsonResource
{
    public function toArray($request): array
    {
        $target = (float) $this->target_value;
        $current = (float) $this->current_value;

        if (in_array($this->target_metric, Goal::LOWER_IS_BETTER, true)) {
            $pct = ($current > 0 && $target > 0) ? min(100, $target / $current * 100) : 0;
        } else {
            $pct = $target > 0 ? min(100, $current / $target * 100) : 0;
        }

        return [
            'id'            => $this->id,
            'user_id'       => $this->user_id,
            'sport_id'      => $this->sport_id,
            'sport'         => $this->whenLoaded('sport', fn () => [
                'id' => $this->sport->id, 'name' => $this->sport->name, 'slug' => $this->sport->slug,
            ]),
            'title'         => $this->title,
            'target_metric' => $this->target_metric,
            'current_value' => $current,
            'target_value'  => $target,
            'progress_pct'  => round($pct, 1),
            'deadline'      => $this->deadline?->toDateString(),
            'status'        => $this->status,
            'created_at'    => $this->created_at?->toIso8601String(),
            'updated_at'    => $this->updated_at?->toIso8601String(),
        ];
    }
}
