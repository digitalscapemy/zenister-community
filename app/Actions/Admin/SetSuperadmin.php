<?php

namespace App\Actions\Admin;

use App\Audit\Audit;
use App\Enums\AdminRole;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use LogicException;

/**
 * Grant or remove access to /admin.
 */
class SetSuperadmin
{
    /**
     * @param  User|null  $by  The admin doing it. Null when it is done from the command line.
     */
    public function handle(User $user, bool $superadmin, ?User $by = null): void
    {
        if (! $superadmin && $by !== null && $by->is($user)) {
            throw new LogicException('You cannot remove your own superadmin access.');
        }

        DB::transaction(function () use ($user, $superadmin, $by) {
            // Not mass assignable on purpose.
            $user->forceFill(['admin_role' => $superadmin ? AdminRole::Superadmin : null])->save();

            if (! $user->wasChanged('admin_role')) {
                return;
            }

            Audit::admin(
                $superadmin ? 'admin.user.superadmin_granted' : 'admin.user.superadmin_revoked',
                $user,
                $by === null && app()->runningInConsole() ? ['via' => 'zenister:make-superadmin'] : [],
                summary: $user->email,
                by: $by,
            );
        });
    }
}
