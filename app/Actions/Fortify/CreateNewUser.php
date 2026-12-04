<?php

namespace App\Actions\Fortify;

use App\Actions\Teams\CreateTeam;
use App\Concerns\PasswordValidationRules;
use App\Concerns\ProfileValidationRules;
use App\Models\User;
use App\Models\UserConsent;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Laravel\Fortify\Contracts\CreatesNewUsers;

class CreateNewUser implements CreatesNewUsers
{
    use PasswordValidationRules, ProfileValidationRules;

    public function __construct(private CreateTeam $createTeam)
    {
        //
    }

    /**
     * Validate and create a newly registered user.
     *
     * @param  array<string, string>  $input
     */
    public function create(array $input): User
    {
        Validator::make($input, [
            ...$this->profileRules(),
            'password' => $this->passwordRules(),
            // The checkbox under the form: the terms and the privacy notice.
            'terms' => ['accepted'],
        ], [
            'terms.accepted' => __('Please agree to the terms and the privacy notice to create an account.'),
        ])->validate();

        return $this->store($input['name'], $input['email'], $input['password'], consent: 'register');
    }

    /**
     * Create the account together with its personal workspace. Every way of
     * signing up goes through here.
     *
     * A null password is an account that signs in with Google or GitHub only.
     *
     * `$consent` says where the person agreed to the terms and the privacy
     * notice: 'register' is the ticked checkbox; a provider name is having
     * continued with that provider under the notice next to its button.
     * The agreement is recorded with the account (the UserConsent model).
     */
    public function store(string $name, string $email, ?string $password, bool $emailVerified = false, string $consent = 'register'): User
    {
        return DB::transaction(function () use ($name, $email, $password, $emailVerified, $consent) {
            $user = new User([
                'name' => $name,
                'email' => $email,
                'password' => $password,
            ]);

            if ($emailVerified) {
                $user->forceFill(['email_verified_at' => now()]);
            }

            $user->save();

            $this->createTeam->handle($user, $user->name."'s Workspace", isPersonal: true);

            UserConsent::recordSignUp($user, $consent, explicit: $consent === 'register', request: request());

            return $user;
        });
    }
}
