<?php

namespace App\Http\Requests\Teams;

use App\Enums\TeamRole;
use App\Models\Team;
use Closure;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class UpdateTeamMemberRequest extends FormRequest
{
    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'role' => [
                'required',
                'string',
                // Owner is never assignable here, and nobody may grant a role above their own.
                Rule::in(array_column(TeamRole::assignable(), 'value')),
                function (string $attribute, mixed $value, Closure $fail): void {
                    $team = $this->route('team');
                    $granted = is_string($value) ? TeamRole::tryFrom($value) : null;
                    $actor = $team instanceof Team ? $this->user()?->teamRole($team) : null;

                    if ($granted !== null && ($actor === null || ! $actor->isAtLeast($granted))) {
                        $fail(__('You cannot give someone a role higher than your own.'));
                    }
                },
            ],
        ];
    }
}
