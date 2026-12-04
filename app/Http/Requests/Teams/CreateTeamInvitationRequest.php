<?php

namespace App\Http\Requests\Teams;

use App\Enums\TeamRole;
use App\Models\Team;
use App\Rules\UniqueTeamInvitation;
use Closure;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class CreateTeamInvitationRequest extends FormRequest
{
    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        $team = $this->route('team');

        abort_if(! $team instanceof Team, 404);

        return [
            'email' => ['required', 'string', 'email', 'max:255', new UniqueTeamInvitation($team)],
            'role' => [
                'required',
                'string',
                // Owner is never grantable by invitation, and nobody may grant a role above their own.
                Rule::in(array_column(TeamRole::assignable(), 'value')),
                function (string $attribute, mixed $value, Closure $fail) use ($team): void {
                    $granted = is_string($value) ? TeamRole::tryFrom($value) : null;
                    $inviter = $this->user()?->teamRole($team);

                    if ($granted !== null && ($inviter === null || ! $inviter->isAtLeast($granted))) {
                        $fail(__('You cannot invite someone with a role higher than your own.'));
                    }
                },
            ],
        ];
    }
}
