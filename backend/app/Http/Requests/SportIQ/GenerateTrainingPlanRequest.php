<?php

namespace App\Http\Requests\SportIQ;

use Illuminate\Foundation\Http\FormRequest;

class GenerateTrainingPlanRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'sport_id'            => ['nullable', 'integer', 'exists:sports,id'],
            'goal_description'    => ['required_without:target_distance_km', 'nullable', 'string', 'min:2', 'max:255'],
            'total_weeks'         => ['nullable', 'integer', 'min:2', 'max:24'],
            'start_date'          => ['nullable', 'date_format:Y-m-d'],
            'current_distance_km' => ['nullable', 'numeric', 'gt:0', 'max:100'],
            'target_distance_km'  => ['nullable', 'numeric', 'gt:0', 'max:100'],
            'current_time_min'    => ['nullable', 'numeric', 'gt:0', 'max:600'],
            'target_time_min'     => ['nullable', 'numeric', 'gt:0', 'max:600'],
            'goal_id'             => ['nullable', 'integer', 'exists:goals,id'],
            'link_goal'           => ['nullable', 'boolean'],
        ];
    }
}
