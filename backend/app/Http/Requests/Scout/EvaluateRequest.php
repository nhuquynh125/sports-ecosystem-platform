<?php
namespace App\Http\Requests\Scout;

use Illuminate\Foundation\Http\FormRequest;

/**
 * Either evaluate an existing profile (`athlete_profile_id`) or send the metrics inline;
 * inline metrics are saved to the target user's athlete profile first.
 */
class EvaluateRequest extends FormRequest
{
    public function authorize(): bool { return true; }

    public function rules(): array
    {
        return array_merge(StoreAthleteProfileRequest::profileRules(), [
            'athlete_profile_id' => ['sometimes', 'integer', 'exists:athlete_profiles,id'],
            'age'                => ['required_without:athlete_profile_id', 'integer', 'min:8', 'max:80'],
            'sport_id'           => ['nullable', 'integer', 'exists:sports,id'],
        ]);
    }
}
