<?php

namespace App\Actions\Admin;

use App\Audit\Audit;
use App\Models\User;
use Illuminate\Support\Facades\DB;

/**
 * Switch off an account's two-factor authentication, for someone who lost
 * their authenticator app and recovery codes. Passkeys are left alone.
 */
class ResetUserTwoFactor
{
    public function handle(User $user, ?User $by = null): void
    {
        DB::transaction(function () use ($user, $by) {
            // Written directly, not through Fortify's action: that one fires
            // the event for "the user switched it off themselves".
            $user->forceFill([
                'two_factor_secret' => null,
                'two_factor_recovery_codes' => null,
                'two_factor_confirmed_at' => null,
            ])->save();

            Audit::admin('admin.user.two_factor_reset', $user, summary: $user->email, by: $by);
        });
    }
}
