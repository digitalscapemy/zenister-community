<?php

namespace App\Actions\Admin;

use App\Audit\Audit;
use App\Models\User;
use Illuminate\Support\Facades\Password;

/**
 * Email an account the same password reset link the "Forgot password" form
 * sends. The admin never sees the link or the password.
 */
class SendUserPasswordReset
{
    /**
     * Returns the broker status: Password::RESET_LINK_SENT when the email
     * went out, Password::RESET_THROTTLED when one was sent moments ago.
     */
    public function handle(User $user, ?User $by = null): string
    {
        $status = Password::broker(config('fortify.passwords'))->sendResetLink(['email' => $user->email]);

        if ($status === Password::RESET_LINK_SENT) {
            Audit::admin('admin.user.password_reset_sent', $user, summary: $user->email, by: $by);
        }

        return $status;
    }
}
