<?php

namespace App\Actions\Admin;

use App\Audit\Audit;
use App\Http\Middleware\EnsureSessionIsCurrent;
use App\Models\User;
use Illuminate\Contracts\Session\Session;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Throwable;

/**
 * End every session an account has, on every device.
 */
class SignOutUser
{
    public function handle(User $user, ?User $by = null): void
    {
        DB::transaction(function () use ($user, $by) {
            $this->endSessions($user);

            Audit::admin('admin.user.signed_out_everywhere', $user, summary: $user->email, by: $by);
        });
    }

    /**
     * Invalidate the account's sessions and "remember me" cookies, without
     * an audit entry of its own (used by SuspendUser, which writes one).
     */
    public function endSessions(User $user): void
    {
        $this->raiseSessionVersion($user);

        if (config('session.driver') !== 'database') {
            return;
        }

        try {
            // The database driver also lets us drop the rows right away.
            DB::table((string) config('session.table', 'sessions'))->where('user_id', $user->id)->delete();
        } catch (Throwable $e) {
            report($e);
        }
    }

    /**
     * End every session of the account except the one making this request:
     * what a change of password does, so that whoever else was signed in
     * (with the old password, or a stolen cookie) is not any more.
     */
    public function endOtherSessions(User $user, Session $current): void
    {
        $this->raiseSessionVersion($user);

        // This session moves to the new number and carries on.
        $current->put(EnsureSessionIsCurrent::SESSION_KEY, $user->session_version);

        if (config('session.driver') !== 'database') {
            return;
        }

        try {
            DB::table((string) config('session.table', 'sessions'))
                ->where('user_id', $user->id)
                ->where('id', '!=', $current->getId())
                ->delete();
        } catch (Throwable $e) {
            report($e);
        }
    }

    private function raiseSessionVersion(User $user): void
    {
        $user->forceFill([
            // Open sessions carry the old number and are ended on their
            // next request (EnsureSessionIsCurrent), whatever the driver.
            'session_version' => $user->session_version + 1,
            // Invalidates "remember me" cookies.
            'remember_token' => Str::random(60),
        ])->save();
    }
}
