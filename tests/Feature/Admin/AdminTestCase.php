<?php

namespace Tests\Feature\Admin;

use App\Enums\AdminRole;
use App\Enums\UserStatus;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

abstract class AdminTestCase extends TestCase
{
    use RefreshDatabase;

    /**
     * A superadmin who can open /admin: two-factor authentication is on.
     */
    protected function superadmin(): User
    {
        $user = User::factory()->withTwoFactor()->create();
        $user->forceFill(['admin_role' => AdminRole::Superadmin])->save();

        return $user;
    }

    protected function suspend(User $user): User
    {
        $user->forceFill(['status' => UserStatus::Suspended])->save();

        return $user;
    }
}
