<?php

namespace Tests\Feature\Admin;

use App\Models\User;
use Database\Seeders\DemoSeeder;

class MakeSuperadminCommandTest extends AdminTestCase
{
    public function test_it_makes_an_existing_user_a_superadmin(): void
    {
        $user = User::factory()->create(['email' => 'owner@example.com']);

        $this->artisan('zenister:make-superadmin', ['email' => 'Owner@Example.com'])
            ->expectsOutputToContain('is now a superadmin')
            ->assertSuccessful();

        $this->assertTrue($user->refresh()->isSuperadmin());
    }

    public function test_it_fails_for_an_unknown_email(): void
    {
        $this->artisan('zenister:make-superadmin', ['email' => 'nobody@example.com'])
            ->expectsOutputToContain('No user with the email')
            ->assertFailed();

        $this->assertSame(0, User::query()->whereNotNull('admin_role')->count());
    }

    public function test_it_can_revoke_access(): void
    {
        $admin = $this->superadmin();

        $this->artisan('zenister:make-superadmin', ['email' => $admin->email, '--revoke' => true])
            ->assertSuccessful();

        $this->assertFalse($admin->refresh()->isSuperadmin());
    }

    public function test_the_demo_user_is_a_superadmin_in_local_only(): void
    {
        $this->seed(DemoSeeder::class);

        $this->assertNull(User::query()->where('email', 'demo@zenister.test')->first());

        $this->app->detectEnvironment(fn (): string => 'local');
        $this->seed(DemoSeeder::class);

        $this->assertTrue(User::query()->where('email', 'demo@zenister.test')->firstOrFail()->isSuperadmin());
    }
}
