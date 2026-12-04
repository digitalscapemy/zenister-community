<?php

use App\Models\User;
use Inertia\Testing\AssertableInertia as Assert;

/**
 * An account that signed up with Google or GitHub: it has no password.
 */
function socialOnlyUser(): User
{
    return User::factory()->create(['password' => null, 'email' => 'social@example.com']);
}

it('lets an account without a password delete itself by typing its email address', function () {
    $user = socialOnlyUser();

    $this->actingAs($user)
        ->delete(route('profile.destroy'), ['email' => 'social@example.com'])
        ->assertSessionHasNoErrors()
        ->assertRedirect(route('home'));

    $this->assertGuest();

    expect($user->fresh())->toBeNull()
        // The entry says an account was deleted, not whose (PDPA).
        ->and(auditEntry('auth.account.deleted'))->not->toBeNull()
        ->and(auditEntry('auth.account.deleted')?->changes)->toBeNull();
});

it('accepts the email address in any letter case, with spaces around it', function () {
    $user = socialOnlyUser();

    $this->actingAs($user)
        ->delete(route('profile.destroy'), ['email' => '  Social@Example.COM '])
        ->assertSessionHasNoErrors();

    expect($user->fresh())->toBeNull();
});

it('keeps the account when the email address is wrong or missing', function (array $input) {
    $user = socialOnlyUser();

    $this->actingAs($user)
        ->from(route('profile.edit'))
        ->delete(route('profile.destroy'), $input)
        ->assertSessionHasErrors('email')
        ->assertRedirect(route('profile.edit'));

    $this->assertAuthenticatedAs($user);

    expect($user->fresh())->not->toBeNull()
        ->and(auditEntry('auth.account.deleted'))->toBeNull();
})->with([
    'another address' => [['email' => 'someone-else@example.com']],
    'nothing' => [[]],
    'an empty string' => [['email' => '']],
    'a password instead' => [['password' => 'password']],
    'not a string' => [['email' => ['social@example.com']]],
]);

it('still asks an account with a password for that password', function (array $input) {
    $user = User::factory()->create(['email' => 'password@example.com']);

    $this->actingAs($user)
        ->from(route('profile.edit'))
        ->delete(route('profile.destroy'), $input)
        ->assertSessionHasErrors('password');

    expect($user->fresh())->not->toBeNull();
})->with([
    'only its email address' => [['email' => 'password@example.com']],
    'a wrong password' => [['password' => 'wrong-password']],
    'nothing' => [[]],
]);

it('deletes an account with a password once the password is right', function () {
    $user = User::factory()->create();

    $this->actingAs($user)
        ->delete(route('profile.destroy'), ['password' => 'password'])
        ->assertSessionHasNoErrors()
        ->assertRedirect(route('home'));

    expect($user->fresh())->toBeNull();
});

it('tells the profile page which confirmation to ask for', function (User $user, bool $hasPassword) {
    $this->actingAs($user)
        ->get(route('profile.edit'))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page->where('hasPassword', $hasPassword));
})->with([
    'with a password' => [fn () => User::factory()->create(), true],
    'without a password' => [fn () => socialOnlyUser(), false],
]);

it('does not let a signed-out visitor delete anything', function () {
    $user = socialOnlyUser();

    $this->delete(route('profile.destroy'), ['email' => 'social@example.com'])->assertRedirect(route('login'));

    expect($user->fresh())->not->toBeNull();
});
