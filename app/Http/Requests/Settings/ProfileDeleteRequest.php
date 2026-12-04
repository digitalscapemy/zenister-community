<?php

namespace App\Http\Requests\Settings;

use App\Actions\Account\DeleteAccount;
use App\Concerns\PasswordValidationRules;
use Closure;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Str;
use Illuminate\Validation\Validator;

class ProfileDeleteRequest extends FormRequest
{
    use PasswordValidationRules;

    /**
     * Get the validation rules that apply to the request.
     *
     * An account with a password confirms with it. An account without one
     * (signed up with Google or GitHub, see RequirePasswordWhenSet) has
     * nothing to type in, so it confirms by typing its own email address:
     * proof that the delete is deliberate, on a session that is already
     * signed in.
     *
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        if ($this->user()->hasPassword()) {
            return [
                'password' => $this->currentPasswordRules(),
            ];
        }

        return [
            'email' => [
                'required',
                'string',
                function (string $attribute, mixed $value, Closure $fail): void {
                    if (! is_string($value) || Str::lower(trim($value)) !== Str::lower($this->user()->email)) {
                        $fail(__('Type the email address of this account to confirm.'));
                    }
                },
            ],
        ];
    }

    /**
     * An account that is the only owner of a workspace other people work in
     * cannot go: they would be left with a workspace nobody can manage. The
     * message is shown under the confirmation field.
     *
     * @return array<int, Closure(Validator): void>
     */
    public function after(): array
    {
        return [
            function (Validator $validator): void {
                if ($validator->errors()->isNotEmpty()) {
                    return;
                }

                $blockers = app(DeleteAccount::class)->blockers($this->user());

                if ($blockers->isNotEmpty()) {
                    $validator->errors()->add(
                        $this->user()->hasPassword() ? 'password' : 'email',
                        __('You own :names with other members. Remove the members or delete the workspace first.', [
                            'names' => $blockers->map(fn ($team) => '"'.$team->name.'"')->join(', ', ' and '),
                        ]),
                    );
                }
            },
        ];
    }
}
