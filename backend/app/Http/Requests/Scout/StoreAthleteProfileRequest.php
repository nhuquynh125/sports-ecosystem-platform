<?php
namespace App\Http\Requests\Scout;

use Illuminate\Foundation\Http\FormRequest;

class StoreAthleteProfileRequest extends FormRequest
{
    /** Fields that live on `athlete_profiles` (besides user_id). */
    public const PROFILE_FIELDS = [
        'age', 'gender', 'height_cm', 'weight_kg', 'sprint_100m_sec',
        'run_5km_min', 'vertical_jump_cm', 'agility_sec', 'endurance_level',
    ];

    public function authorize(): bool { return true; }

    public static function profileRules(): array
    {
        return [
            'user_id'          => ['sometimes', 'integer', 'exists:users,id'],
            'age'              => ['required', 'integer', 'min:8', 'max:80'],
            'gender'           => ['nullable', 'string', 'in:male,female,other'],
            'height_cm'        => ['nullable', 'numeric', 'min:100', 'max:250'],
            'weight_kg'        => ['nullable', 'numeric', 'min:25', 'max:250'],
            'sprint_100m_sec'  => ['nullable', 'numeric', 'min:9', 'max:30'],
            'run_5km_min'      => ['nullable', 'numeric', 'min:12', 'max:90'],
            'vertical_jump_cm' => ['nullable', 'numeric', 'min:5', 'max:150'],
            'agility_sec'      => ['nullable', 'numeric', 'min:5', 'max:30'],
            'endurance_level'  => ['nullable', 'integer', 'min:1', 'max:10'],
        ];
    }

    public function rules(): array { return self::profileRules(); }
}
