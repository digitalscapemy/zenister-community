<?php

namespace App\Http\Requests\Settings;

use App\Concerns\PasswordValidationRules;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;

class PasswordUpdateRequest extends FormRequest
{
    use PasswordValidationRules;

    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        // Accounts created with Google or GitHub have no password yet, so there is nothing to check.
        $current = $this->user()?->hasPassword() === false
            ? ['prohibited']
            : $this->currentPasswordRules();

        return [
            'current_password' => $current,
            'password' => $this->passwordRules(),
        ];
    }
}
