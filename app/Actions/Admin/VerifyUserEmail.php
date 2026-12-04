<?php

namespace App\Actions\Admin;

use App\Audit\Audit;
use App\Models\User;
use Illuminate\Support\Facades\DB;

/**
 * Treat an account's email address as verified without the person clicking
 * the link in their email.
 */
class VerifyUserEmail
{
    public function handle(User $user, ?User $by = null): void
    {
        if ($user->hasVerifiedEmail()) {
            return;
        }

        DB::transaction(function () use ($user, $by) {
            // Not mass assignable on purpose.
            $user->forceFill(['email_verified_at' => now()])->save();

            Audit::admin('admin.user.email_verified', $user, summary: $user->email, by: $by);
        });
    }
}
