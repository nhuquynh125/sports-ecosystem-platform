<?php
namespace App\Http\Requests\SportIQ;

use Illuminate\Foundation\Http\FormRequest;

/**
 * Only title, target_value and deadline can change. Sport and metric are fixed once created,
 * and current_value / status are always derived from the workouts.
 */
class UpdateGoalRequest extends FormRequest
{
    public function authorize(): bool { return true; }

    public function rules(): array
    {
        return [
            'title'        => ['sometimes', 'string', 'min:2', 'max:150'],
            'target_value' => ['sometimes', 'numeric', 'gt:0', 'max:100000'],
            'deadline'     => ['sometimes', 'date_format:Y-m-d', 'after_or_equal:today'],
        ];
    }
}
