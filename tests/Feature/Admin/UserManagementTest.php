<?php

namespace Tests\Feature\Admin;

use App\Actions\Admin\SetSuperadmin;
use App\Actions\Admin\SuspendUser;
use App\Enums\UserStatus;
use App\Filament\Resources\Users\Pages\EditUser;
use App\Filament\Resources\Users\Pages\ListUsers;
use App\Filament\Resources\Users\Pages\ViewUser;
use App\Http\Middleware\EnsureAccountIsActive;
use App\Models\User;
use Filament\Actions\Testing\TestAction;
use Livewire\Livewire;
use LogicException;

class UserManagementTest extends AdminTestCase
{
    public function test_a_suspended_user_cannot_log_in(): void
    {
        $user = $this->suspend(User::factory()->create());

        $response = $this->from(route('login'))->post(route('login.store'), [
            'email' => $user->email,
            'password' => 'password',
        ]);

        $this->assertGuest();
        $response->assertSessionHasErrors(['email' => EnsureAccountIsActive::MESSAGE]);
    }

    public function test_a_suspended_user_with_the_wrong_password_gets_the_usual_error(): void
    {
        $user = $this->suspend(User::factory()->create());

        $response = $this->from(route('login'))->post(route('login.store'), [
            'email' => $user->email,
            'password' => 'wrong-password',
        ]);

        $this->assertGuest();
        $response->assertSessionHasErrors('email');
        $this->assertNotSame(EnsureAccountIsActive::MESSAGE, session('errors')->first('email'));
    }

    public function test_an_active_user_can_still_log_in(): void
    {
        $user = User::factory()->create();

        $this->post(route('login.store'), ['email' => $user->email, 'password' => 'password']);

        $this->assertAuthenticatedAs($user);
    }

    public function test_a_user_suspended_while_signed_in_is_signed_out_on_the_next_request(): void
    {
        $user = User::factory()->create();

        $this->actingAs($user);
        $this->suspend($user);

        $this->get(route('plan', ['workspace' => $user->currentTeam]))->assertRedirect(route('login'));
        $this->assertGuest();
    }

    public function test_suspending_from_the_admin_panel_records_the_reason(): void
    {
        $this->actingAs($this->superadmin());
        $user = User::factory()->create();

        Livewire::test(ListUsers::class)
            ->callAction(TestAction::make('suspend')->table($user), data: ['reason' => 'Spam'])
            ->assertHasNoFormErrors();

        $user->refresh();

        $this->assertSame(UserStatus::Suspended, $user->status);
        $this->assertSame('Spam', $user->status_reason);

        Livewire::test(ListUsers::class)->callAction(TestAction::make('unsuspend')->table($user));

        $user->refresh();

        $this->assertSame(UserStatus::Active, $user->status);
        $this->assertNull($user->status_reason);
    }

    public function test_an_admin_cannot_suspend_themselves(): void
    {
        $this->actingAs($admin = $this->superadmin());

        Livewire::test(ListUsers::class)->assertActionHidden(TestAction::make('suspend')->table($admin));

        $this->expectException(LogicException::class);

        app(SuspendUser::class)->handle($admin, null, $admin);
    }

    public function test_an_admin_can_grant_and_remove_superadmin_access(): void
    {
        $this->actingAs($this->superadmin());
        $user = User::factory()->create();

        Livewire::test(ListUsers::class)->callAction(TestAction::make('makeSuperadmin')->table($user));

        $this->assertTrue($user->refresh()->isSuperadmin());

        Livewire::test(ListUsers::class)->callAction(TestAction::make('removeSuperadmin')->table($user));

        $this->assertFalse($user->refresh()->isSuperadmin());
    }

    public function test_an_admin_cannot_remove_their_own_superadmin_access(): void
    {
        $this->actingAs($admin = $this->superadmin());

        Livewire::test(ListUsers::class)->assertActionHidden(TestAction::make('removeSuperadmin')->table($admin));
        Livewire::test(ViewUser::class, ['record' => $admin->getRouteKey()])->assertActionHidden('removeSuperadmin');

        try {
            app(SetSuperadmin::class)->handle($admin, false, $admin);
            $this->fail('Removing your own superadmin access should not be allowed.');
        } catch (LogicException) {
            $this->assertTrue($admin->refresh()->isSuperadmin());
        }
    }

    public function test_an_admin_can_mark_an_email_as_verified(): void
    {
        $this->actingAs($this->superadmin());
        $user = User::factory()->unverified()->create();

        Livewire::test(ListUsers::class)->callAction(TestAction::make('verifyEmail')->table($user));

        $this->assertNotNull($user->refresh()->email_verified_at);
    }

    public function test_an_admin_can_edit_name_and_email(): void
    {
        $this->actingAs($this->superadmin());
        $user = User::factory()->create();
        $other = User::factory()->create();

        Livewire::test(EditUser::class, ['record' => $user->getRouteKey()])
            ->fillForm(['name' => 'New Name', 'email' => $other->email])
            ->call('save')
            ->assertHasFormErrors(['email' => 'unique']);

        Livewire::test(EditUser::class, ['record' => $user->getRouteKey()])
            ->fillForm(['name' => 'New Name', 'email' => 'New.Address@Example.com'])
            ->call('save')
            ->assertHasNoFormErrors();

        $user->refresh();

        $this->assertSame('New Name', $user->name);
        $this->assertSame('new.address@example.com', $user->email);
    }

    public function test_users_can_be_searched_and_filtered(): void
    {
        $this->actingAs($this->superadmin());
        $active = User::factory()->create(['name' => 'Aminah Active']);
        $suspended = $this->suspend(User::factory()->create(['name' => 'Salim Suspended']));

        Livewire::test(ListUsers::class)
            ->searchTable('Aminah')
            ->assertCanSeeTableRecords([$active])
            ->assertCanNotSeeTableRecords([$suspended])
            ->searchTable()
            ->filterTable('status', UserStatus::Suspended->value)
            ->assertCanSeeTableRecords([$suspended])
            ->assertCanNotSeeTableRecords([$active]);
    }

    public function test_the_user_page_lists_their_workspaces(): void
    {
        $this->actingAs($this->superadmin());
        $user = User::factory()->create();

        $this->assertNotNull($user->currentTeam);

        Livewire::test(ViewUser::class, ['record' => $user->getRouteKey()])
            ->assertSee($user->currentTeam->name);
    }

    public function test_superadmin_and_status_cannot_be_mass_assigned(): void
    {
        $user = User::factory()->create();

        $user->fill(['admin_role' => 'superadmin', 'status' => 'suspended'])->save();

        $this->assertFalse($user->refresh()->isSuperadmin());
        $this->assertFalse($user->isSuspended());
    }
}
