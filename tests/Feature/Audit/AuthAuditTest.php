<?php

use App\Audit\AuditActor;
use App\Models\AuditLog;
use App\Models\User;
use Illuminate\Auth\Notifications\ResetPassword;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Schema;
use Laravel\Fortify\Actions\DisableTwoFactorAuthentication;
use Laravel\Fortify\Events\TwoFactorAuthenticationConfirmed;
use Laravel\Socialite\Facades\Socialite;
use Laravel\Socialite\Two\User as SocialiteUser;

it('records a login', function () {
    $user = User::factory()->create();

    $this->post(route('login.store'), ['email' => $user->email, 'password' => 'password']);

    $this->assertAuthenticatedAs($user);

    $entry = auditEntry('auth.login');

    expect($entry->actor_type)->toBe(AuditActor::User)
        ->and($entry->actor_id)->toBe($user->id)
        ->and($entry->subject_id)->toBe((string) $user->id)
        ->and($entry->team_id)->toBeNull()
        ->and($entry->ip)->toBe('127.0.0.1');
});

it('records a failed login with the email address only', function () {
    $user = User::factory()->create();

    $this->post(route('login.store'), ['email' => $user->email, 'password' => 'not-my-password-42']);

    $this->assertGuest();

    $entry = auditEntry('auth.login_failed');

    expect($entry->actor_type)->toBe(AuditActor::System)
        ->and($entry->actor_id)->toBeNull()
        ->and($entry->changes)->toBe(['email' => $user->email])
        ->and((string) json_encode($entry->getAttributes()))->not->toContain('not-my-password-42')
        ->and(auditEntry('auth.login'))->toBeNull();
});

it('records a password change, and setting a first password', function () {
    $user = User::factory()->create();

    $this->actingAs($user)->put(route('user-password.update'), [
        'current_password' => 'password',
        'password' => 'a-New-password-123!',
        'password_confirmation' => 'a-New-password-123!',
    ])->assertSessionHasNoErrors();

    $changed = auditEntry('auth.password.changed');

    expect($changed->actor_id)->toBe($user->id)
        ->and((string) json_encode($changed->getAttributes()))->not->toContain('a-New-password-123!');

    $social = User::factory()->create(['password' => null]);

    // Another person in a fresh browser: the session above now carries the first
    // account's session version, which would sign this one out (EnsureSessionIsCurrent).
    $this->flushSession();

    $this->actingAs($social)->put(route('user-password.update'), [
        'password' => 'a-New-password-123!',
        'password_confirmation' => 'a-New-password-123!',
    ])->assertSessionHasNoErrors();

    expect(auditEntry('auth.password.set')?->actor_id)->toBe($social->id);
});

it('records nothing when the password change is refused', function () {
    $user = User::factory()->create();

    $this->actingAs($user)->put(route('user-password.update'), [
        'current_password' => 'wrong',
        'password' => 'a-New-password-123!',
        'password_confirmation' => 'a-New-password-123!',
    ])->assertSessionHasErrors('current_password');

    expect(AuditLog::query()->where('action', 'like', 'auth.password.%')->count())->toBe(0);
});

it('records a password reset made with the emailed link', function () {
    Notification::fake();

    $user = User::factory()->create();

    $this->post(route('password.email'), ['email' => $user->email]);

    Notification::assertSentTo($user, ResetPassword::class, function (ResetPassword $notification) use ($user) {
        $this->post(route('password.update'), [
            'token' => $notification->token,
            'email' => $user->email,
            'password' => 'a-New-password-123!',
            'password_confirmation' => 'a-New-password-123!',
        ])->assertSessionHasNoErrors();

        return true;
    });

    expect(auditEntry('auth.password.reset')?->subject_id)->toBe((string) $user->id);
});

it('records two-factor being turned on and off', function () {
    $user = User::factory()->withTwoFactor()->create();

    $this->actingAs($user);

    TwoFactorAuthenticationConfirmed::dispatch($user);

    expect(auditEntry('auth.two_factor.enabled')?->actor_id)->toBe($user->id);

    app(DisableTwoFactorAuthentication::class)($user);

    expect($user->fresh()->two_factor_secret)->toBeNull()
        ->and(auditEntry('auth.two_factor.disabled')?->actor_id)->toBe($user->id);
});

it('records a social account being linked and unlinked', function () {
    config([
        'services.google.enabled' => true,
        'services.google.client_id' => 'google-client-id',
        'services.google.client_secret' => 'google-client-secret',
        'services.google.redirect' => '/auth/google/callback',
    ]);

    Socialite::fake('google', (new SocialiteUser)
        ->setRaw(['sub' => 'g-1', 'email' => 'me@gmail.com', 'email_verified' => true])
        ->map(['id' => 'g-1', 'name' => 'Me', 'email' => 'me@gmail.com']));

    $user = User::factory()->create();

    $this->actingAs($user)
        ->withSession(['auth.password_confirmed_at' => time()])
        ->post(route('social.link', 'google'));

    $this->get(route('social.callback', ['google', 'code' => 'code', 'state' => 'state']))
        ->assertRedirect(route('security.edit'));

    $linked = auditEntry('auth.social.linked');

    expect($user->socialIdentities()->count())->toBe(1)
        ->and($linked->actor_id)->toBe($user->id)
        ->and($linked->changes)->toBe(['provider' => 'google', 'provider_email' => 'me@gmail.com']);

    $this->withSession(['auth.password_confirmed_at' => time()])->delete(route('social.unlink', 'google'));

    expect($user->socialIdentities()->count())->toBe(0)
        ->and(auditEntry('auth.social.unlinked')?->changes)->toBe(['provider' => 'google', 'provider_email' => 'me@gmail.com']);
});

it('does not stop a login when the audit log cannot be written', function () {
    $user = User::factory()->create();

    Schema::drop('audit_logs');

    $this->withoutExceptionHandling()
        ->post(route('login.store'), ['email' => $user->email, 'password' => 'password']);

    $this->assertAuthenticatedAs($user);
});
