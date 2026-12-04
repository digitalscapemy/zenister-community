<?php

use App\Actions\Admin\SignOutUser;
use App\Audit\AuditActor;
use App\Enums\UserStatus;
use App\Filament\Resources\Users\Pages\ListUsers;
use App\Filament\Resources\Users\Pages\ViewUser;
use App\Http\Middleware\EnsureSessionIsCurrent;
use App\Models\AuditLog;
use App\Models\User;
use Filament\Actions\Testing\TestAction;
use Illuminate\Auth\Notifications\ResetPassword;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Livewire\Livewire;

beforeEach(function () {
    $this->admin = superadmin();
});

/**
 * The test app lives across requests and keeps the signed-in user in memory.
 * A real request loads the user from the database again; this does the same.
 */
function nextRequestLoadsTheUserAgain(): void
{
    auth()->forgetGuards();
}

// ── Send password reset ──────────────────────────────────────────────────────

it('sends the usual password reset email and records who asked for it', function () {
    Notification::fake();

    $user = User::factory()->create();
    $password = $user->password;

    $this->actingAs($this->admin);

    Livewire::test(ListUsers::class)->callAction(TestAction::make('sendPasswordReset')->table($user));

    Notification::assertSentTo($user, ResetPassword::class);

    $entry = auditEntry('admin.user.password_reset_sent');

    expect($entry->actor_type)->toBe(AuditActor::Admin)
        ->and($entry->actor_id)->toBe($this->admin->id)
        ->and($entry->subject_id)->toBe((string) $user->id)
        // The link is for the user alone: nothing of it is kept.
        ->and($entry->changes)->toBeNull()
        ->and($user->fresh()->password)->toBe($password);
});

it('does not send a second link moments after the first', function () {
    Notification::fake();

    $user = User::factory()->create();

    $this->actingAs($this->admin);

    Livewire::test(ListUsers::class)->callAction(TestAction::make('sendPasswordReset')->table($user));
    Livewire::test(ListUsers::class)->callAction(TestAction::make('sendPasswordReset')->table($user));

    Notification::assertSentToTimes($user, ResetPassword::class, 1);

    expect(AuditLog::query()->where('action', 'admin.user.password_reset_sent')->count())->toBe(1);
});

it('offers no password reset for a suspended account', function () {
    $user = User::factory()->create();
    $user->forceFill(['status' => UserStatus::Suspended])->save();

    $this->actingAs($this->admin);

    Livewire::test(ListUsers::class)->assertActionHidden(TestAction::make('sendPasswordReset')->table($user));
});

// ── Sign out everywhere ──────────────────────────────────────────────────────

it('ends a session that was open before "Sign out everywhere"', function () {
    $user = User::factory()->create();

    $this->post(route('login.store'), ['email' => $user->email, 'password' => 'password']);
    $this->assertAuthenticatedAs($user);
    $this->get(route('profile.edit'))->assertOk();

    // The admin presses the button from another browser.
    app(SignOutUser::class)->handle($user->fresh(), $this->admin);
    nextRequestLoadsTheUserAgain();

    $this->get(route('profile.edit'))->assertRedirect(route('login'));
    $this->assertGuest();

    $entry = auditEntry('admin.user.signed_out_everywhere');

    expect($entry->actor_id)->toBe($this->admin->id)
        ->and($entry->subject_id)->toBe((string) $user->id);
});

it('lets the user log straight back in, on a session that then stays open', function () {
    $user = User::factory()->create();

    app(SignOutUser::class)->handle($user, $this->admin);

    $this->post(route('login.store'), ['email' => $user->email, 'password' => 'password']);

    $this->assertAuthenticatedAs($user);
    $this->get(route('profile.edit'))->assertOk();
    nextRequestLoadsTheUserAgain();
    $this->get(route('profile.edit'))->assertOk();

    expect(session(EnsureSessionIsCurrent::SESSION_KEY))->toBe(1);
});

it('stops "remember me" cookies and drops stored sessions', function () {
    config(['session.driver' => 'database']);

    $user = User::factory()->create();
    $token = $user->remember_token;

    DB::table('sessions')->insert([
        ['id' => 'session-of-user', 'user_id' => $user->id, 'payload' => '', 'last_activity' => time()],
        ['id' => 'session-of-admin', 'user_id' => $this->admin->id, 'payload' => '', 'last_activity' => time()],
    ]);

    $this->actingAs($this->admin);

    Livewire::test(ViewUser::class, ['record' => $user->getRouteKey()])->callAction('signOutEverywhere');

    expect($user->fresh()->remember_token)->not->toBe($token)
        ->and($user->fresh()->session_version)->toBe(1)
        ->and(DB::table('sessions')->pluck('id')->all())->toBe(['session-of-admin']);
});

it('leaves other people signed in', function () {
    $user = User::factory()->create();
    $other = User::factory()->create();

    app(SignOutUser::class)->handle($user, $this->admin);

    $this->actingAs($other)->get(route('profile.edit'))->assertOk();
});

it('also ends an admin session inside /admin', function () {
    $this->post(route('login.store'), ['email' => $this->admin->email, 'password' => 'password']);
    $this->post(route('two-factor.login.store'), ['recovery_code' => 'recovery-code-1']);
    $this->assertAuthenticatedAs($this->admin);
    $this->get('/admin')->assertOk();

    app(SignOutUser::class)->handle($this->admin->fresh(), $this->admin);
    nextRequestLoadsTheUserAgain();

    $this->get('/admin')->assertRedirect(route('login'));
    $this->assertGuest();
});

it('signs a suspended user out on every driver, not only the database one', function () {
    $user = User::factory()->create();

    $this->actingAs($this->admin);

    Livewire::test(ListUsers::class)->callAction(TestAction::make('suspend')->table($user), data: ['reason' => null]);

    expect($user->fresh()->session_version)->toBe(1);
});

// ── Reset two-factor ─────────────────────────────────────────────────────────

it('resets two-factor authentication and records it', function () {
    $user = User::factory()->withTwoFactor()->create();

    $this->actingAs($this->admin);

    Livewire::test(ListUsers::class)->callAction(TestAction::make('resetTwoFactor')->table($user));

    $user->refresh();
    $entry = auditEntry('admin.user.two_factor_reset');

    expect($user->two_factor_secret)->toBeNull()
        ->and($user->two_factor_recovery_codes)->toBeNull()
        ->and($user->two_factor_confirmed_at)->toBeNull()
        ->and($user->hasEnabledTwoFactorAuthentication())->toBeFalse()
        ->and($entry->actor_type)->toBe(AuditActor::Admin)
        ->and($entry->actor_id)->toBe($this->admin->id)
        ->and($entry->subject_id)->toBe((string) $user->id)
        // It is the admin's action, not the user switching it off themselves.
        ->and(auditEntry('auth.two_factor.disabled'))->toBeNull();

    // After the reset, the password alone signs them in.
    auth()->logout();
    $this->post(route('login.store'), ['email' => $user->email, 'password' => 'password']);
    $this->assertAuthenticatedAs($user);
});

it('offers the reset only for accounts that have two-factor set up', function () {
    $without = User::factory()->create();
    $with = User::factory()->withTwoFactor()->create();

    $this->actingAs($this->admin);

    Livewire::test(ListUsers::class)
        ->assertActionHidden(TestAction::make('resetTwoFactor')->table($without))
        ->assertActionVisible(TestAction::make('resetTwoFactor')->table($with));
});

it('locks a superadmin out of /admin when their two-factor is reset', function () {
    $other = superadmin();

    $this->actingAs($this->admin);

    Livewire::test(ListUsers::class)->callAction(TestAction::make('resetTwoFactor')->table($other));

    $this->actingAs($other->fresh())->get('/admin')->assertRedirect(route('security.edit'));
});

it('keeps all three actions away from people who are not superadmins', function () {
    $this->actingAs(User::factory()->create());

    Livewire::test(ListUsers::class)->assertForbidden();
});
