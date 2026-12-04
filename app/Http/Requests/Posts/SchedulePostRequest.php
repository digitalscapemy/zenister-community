<?php

namespace App\Http\Requests\Posts;

use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;

/**
 * A time for a post: `at` is a wall clock time in `timezone`
 * ("2026-12-01T09:00") or an exact instant ("2026-12-01T01:00:00Z").
 * `timezone` defaults to the workspace's.
 */
class SchedulePostRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'at' => ['required', 'string', 'max:40'],
            'timezone' => ['sometimes', 'nullable', 'timezone:all'],
            'target_id' => ['sometimes', 'nullable', 'uuid'],
        ];
    }
}
