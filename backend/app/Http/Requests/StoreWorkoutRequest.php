<?php
namespace App\Http\Requests\SportIQ;

use App\Models\Workout;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class StoreWorkoutRequest extends FormRequest
{
    public function authorize(): bool { return true; }

    public function rules(): array
    {
        return [
            'sport_id'         => ['required', 'integer', 'exists:sports,id'],
            // `tomorrow` tolerates clients ahead of the UTC server clock (e.g. Vietnam, UTC+7).
            'workout_date'     => ['required', 'date_format:Y-m-d', 'before_or_equal:tomorrow'],
            'workout_type'     => ['required', Rule::in(Workout::TYPES)],
            'duration_minutes' => ['required', 'integer', 'between:1,1440'],
            'distance_km'      => ['nullable', 'numeric', 'gt:0', 'max:1000'],
            'calories'         => ['nullable', 'integer', 'between:0,20000'],
            'avg_heart_rate'   => ['nullable', 'integer', 'between:30,250'],
            'notes'            => ['nullable', 'string', 'max:2000'],
        ];
    }
}
