<?php

namespace App\Http\Requests\Monitor;

use App\Models\Monitor;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class IndexMonitorRequest extends FormRequest
{
    /**
     * Determine if the user is authorized to make this request.
     */
    public function authorize(): bool
    {
        return $this->user()?->can('viewAny', Monitor::class) ?? false;
    }

    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'search' => [
                'sometimes',
                'required',
                'string',
                'max:100',
            ],

            'status' => [
                'sometimes',
                Rule::in(['pending', 'up', 'down']),
            ],

            'is_active' => [
                'sometimes',
                'boolean',
            ],

            'per_page' => [
                'sometimes',
                'integer',
                'min:1',
                'max:100',
            ],

            'page' => [
                'sometimes',
                'integer',
                'min:1',
            ],

            'sort_by' => [
                'sometimes',
                'required',
                'string',
                Rule::in(['name', 'created_at', 'interval_minutes']),
            ],

            'sort_direction' => [
                'sometimes',
                'required',
                'string',
                Rule::in(['asc', 'desc']),
            ],
        ];
    }
}
