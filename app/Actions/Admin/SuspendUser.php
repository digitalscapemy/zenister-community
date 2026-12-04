<?php

namespace App\Actions\Admin;

use App\Audit\Audit;
use App\Enums\UserStatus;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use LogicException;

/**
 * Bar an account from signing in, or let it back in.
 */
class SuspendUser
{
    public function __construct(private SignOutUser $signOut) {}

    /**
     * Suspend the user and sign them out everywhere.
     */
    public function handle(User $user, ?string $reason = null, ?User $by = null): void
    {
        if ($by !== null && $by->is($user)) {
            throw new LogicException('You cannot suspend your own account.');
        }

        DB::transaction(function () use ($user, $reason, $by) {
            $user->forceFill([
                'status' => UserStatus::Suspended,
                'status_reason' => filled($reason) ? $reason : null,
            ])->save();

            $this->signOut->endSessions($user);

            Audit::admin('admin.user.suspended', $user, ['reason' => $user->status_reason], summary: $user->email, by: $by);
        });
    }

    /**
     * Lift a suspension.
     */
    public function unsuspend(User $user, ?User $by = null): void
    {
        DB::transaction(function () use ($user, $by) {
            $user->forceFill([
                'status' => UserStatus::Active,
                'status_reason' => null,
            ])->save();

            Audit::admin('admin.user.unsuspended', $user, summary: $user->email, by: $by);
        });
    }
}
