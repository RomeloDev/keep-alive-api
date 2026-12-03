<?php

namespace App\Http\Requests\Monitor;

use App\Models\Monitor;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use App\Services\MonitorUrlPolicy;
use Closure;
use InvalidArgumentException;

class StoreMonitorRequest extends FormRequest
{
    /**
     * Determine if the user is authorized to make this request.
     */
    public function authorize(): bool
    {
        return $this->user()?->can('create', Monitor::class) ?? false;
    }

    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'name' => [
                'required',
                'string',
                'max:100',
            ],

            'url' => [
                'bail',
                'required',
                'string',
                'max:2048',
                'url:http,https',

                function (
                    string $attribute,
                    mixed $value,
                    Closure $fail,
                ): void {
                    try {
                        app(MonitorUrlPolicy::class)->validate($value);
                    } catch (InvalidArgumentException $exception) {
                        $fail($exception->getMessage());
                    }
                }
            ],

            'interval_minutes' => [
                'required',
                'integer',
                Rule::in([1, 5, 15, 30]),
            ],

            'timeout_seconds' => [
                'sometimes',
                'required',
                'integer',
                'min:1',
                'max:30',
            ],
        ];
    }
}
