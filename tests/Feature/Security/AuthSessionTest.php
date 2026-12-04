<?php

use App\Http\Middleware\EnsureSessionIsCurrent;
use App\Models\User;
use Illuminate\Auth\Notifications\ResetPassword;
use Illuminate\Support\Facades\Notification;

/*
| A change of password ends every other session of the account; a reset
| ends all of them. And the email address, where resets are sent, changes
| only with a recently confirmed password.
*/

it('signs out every other session when the password is changed, and keeps this one', function () {
    $user = User::factory()->create();
    $rememberToken = $user->remember_token;

    $this->actingAs($user)
        ->withSession([EnsureSessionIsCurrent::SESSION_KEY => 0])
        ->put(route('user-password.update'), [
            'current_password' => 'password',
            'password' => 'new-password',
            'password_confirmation' => 'new-password',
        ])
        ->assertSessionHasNoErrors()
        // This browser moved to the new number…
        ->assertSessionHas(EnsureSessionIsCurrent::SESSION_KEY, 1);

    expect($user->fresh()->session_version)->toBe(1)
        // …"remember me" cookies of other browsers are void…
        ->and($user->fresh()->remember_token)->not->toBe($rememberToken);

    // …and it is still signed in.
    $this->get(route('profile.edit'))->assertOk();
});

it('ends a session that was open elsewhere when the password was changed', function () {
    $user = User::factory()->create();
    $user->forceFill(['session_version' => 1])->save();

    // A browser that signed in before the change.
    $this->actingAs($user)
        ->withSession([EnsureSessionIsCurrent::SESSION_KEY => 0])
        ->get(route('profile.edit'))
        ->assertRedirect(route('login'));

    $this->assertGuest();
});

it('ends every open session when the password is reset by email', function () {
    Notification::fake();

    $user = User::factory()->create();

    $this->post(route('password.email'), ['email' => $user->email]);

    Notification::assertSentTo($user, ResetPassword::class, function (ResetPassword $notification) use ($user) {
        $this->post(route('password.update'), [
            'token' => $notification->token,
            'email' => $user->email,
            'password' => 'another-password',
            'password_confirmation' => 'another-password',
        ])->assertSessionHasNoErrors();

        return true;
    });

    expect($user->fresh()->session_version)->toBe(1);

    $this->actingAs($user->fresh())
        ->withSession([EnsureSessionIsCurrent::SESSION_KEY => 0])
        ->get(route('profile.edit'))
        ->assertRedirect(route('login'));
});

it('asks for the password before the email address changes', function () {
    $user = User::factory()->create(['email' => 'ada@example.com']);

    $this->actingAs($user)
        ->patch(route('profile.update'), ['name' => 'Ada', 'email' => 'attacker@example.com'])
        ->assertRedirect(route('password.confirm'));

    expect($user->fresh()->email)->toBe('ada@example.com')
        ->and($user->fresh()->email_verified_at)->not->toBeNull();

    $this->withSession(['auth.password_confirmed_at' => time()])
        ->patch(route('profile.update'), ['name' => 'Ada', 'email' => 'ada@new.example.com'])
        ->assertRedirect(route('profile.edit'));

    expect($user->fresh()->email)->toBe('ada@new.example.com')
        ->and($user->fresh()->email_verified_at)->toBeNull();
});

it('still lets the name change without confirming the password', function () {
    $user = User::factory()->create(['email' => 'ada@example.com']);

    $this->actingAs($user)
        ->patch(route('profile.update'), ['name' => 'Ada Lovelace', 'email' => 'ada@example.com'])
        ->assertRedirect(route('profile.edit'));

    expect($user->fresh()->name)->toBe('Ada Lovelace');
});
