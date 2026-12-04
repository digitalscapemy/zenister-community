<?php

namespace App\Http\Middleware;

use App\Models\User;
use Illuminate\Auth\Middleware\RequirePassword;
use Illuminate\Http\Request;

/**
 * The `password.confirm` middleware, except that accounts without a password
 * (signed up with Google or GitHub) are let through: they have nothing to
 * confirm, and would otherwise be locked out of their security settings.
 */
class RequirePasswordWhenSet extends RequirePassword
{
    /**
     * Determine if the confirmation timeout has expired.
     *
     * @param  Request  $request
     * @param  int|null  $passwordTimeoutSeconds
     * @return bool
     */
    protected function shouldConfirmPassword($request, $passwordTimeoutSeconds = null)
    {
        $user = $request->user();

        if ($user instanceof User && ! $user->hasPassword()) {
            return false;
        }

        return parent::shouldConfirmPassword($request, $passwordTimeoutSeconds);
    }
}
