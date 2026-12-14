<?php
namespace App\Http\Requests\SportIQ;

use App\Models\Goal;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class StoreGoalRequest extends FormRequest
{
    public function authorize(): bool { return true; }

    public function rules(): array
    {
        return [
            'sport_id'      => ['required', 'integer', 'exists:sports,id'],
            'title'         => ['required', 'string', 'min:2', 'max:150'],
            'target_metric' => ['required', Rule::in(Goal::METRICS)],
            'target_value'  => ['required', 'numeric', 'gt:0', 'max:100000'],
            'deadline'      => ['required', 'date_format:Y-m-d', 'after_or_equal:today'],
        ];
    }
}
