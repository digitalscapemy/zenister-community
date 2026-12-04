<?php

use App\Models\User;
use App\Models\UserConsent;
use App\Support\Turnstile;
use Illuminate\Auth\Notifications\ResetPassword;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Inertia\Testing\AssertableInertia;

/*
| The forms anybody can post to: register and forgot password are rate
| limited and, when Turnstile is switched on in /admin, need a token that
| Cloudflare accepts. Signing up records the agreement to the terms and
| the privacy notice.
*/

function registration(array $overrides = []): array
{
    return [
        'name' => 'Ada Lovelace',
        'email' => 'ada@example.com',
        'password' => 'password',
        'password_confirmation' => 'password',
        'terms' => '1',
        ...$overrides,
    ];
}

function turnstileOn(): void
{
    config([
        'services.turnstile.enabled' => true,
        'services.turnstile.site_key' => 'site-key',
        'services.turnstile.secret_key' => 'secret-key',
    ]);
}

// ── Consent ────────────────────────────────────────────────────────────────

it('does not open an account without agreement to the terms and the privacy notice', function () {
    $this->post(route('register.store'), registration(['terms' => null]))
        ->assertSessionHasErrors('terms');

    $this->assertGuest();
    expect(User::query()->count())->toBe(0);
});

it('records what a new account agreed to, when and from where', function () {
    config(['site.legal.updated' => '2026-11-25']);

    $this->withHeader('User-Agent', 'Test Browser')
        ->post(route('register.store'), registration())
        ->assertSessionHasNoErrors();

    $user = User::query()->where('email', 'ada@example.com')->firstOrFail();
    $consents = UserConsent::query()->where('user_id', $user->id)->orderBy('document')->get();

    expect($consents->pluck('document')->all())->toBe(['privacy', 'terms'])
        ->and($consents->pluck('version')->unique()->all())->toBe(['2026-11-25'])
        ->and($consents->first()->source)->toBe('register')
        ->and($consents->first()->explicit)->toBeTrue()
        ->and($consents->first()->ip)->toBe('127.0.0.1')
        ->and($consents->first()->user_agent)->toBe('Test Browser')
        ->and($consents->first()->accepted_at)->not->toBeNull();
});

// ── Rate limits ────────────────────────────────────────────────────────────

it('limits how many accounts one address can try to open', function () {
    foreach (range(1, 6) as $i) {
        $this->post(route('register.store'), registration(['email' => 'not-an-email']))
            ->assertSessionHasErrors('email');
    }

    $this->post(route('register.store'), registration())->assertSessionHas('errors', fn ($errors) => str_contains(implode(' ', $errors->all()), 'Too many attempts'));

    expect(User::query()->count())->toBe(0);
});

it('limits how many reset links one address can ask for', function () {
    Notification::fake();

    foreach (range(1, 6) as $i) {
        $this->post(route('password.email'), ['email' => "nobody{$i}@example.com"]);
    }

    $user = User::factory()->create();

    $this->post(route('password.email'), ['email' => $user->email])->assertSessionHas('errors', fn ($errors) => str_contains(implode(' ', $errors->all()), 'Too many attempts'));

    Notification::assertNothingSentTo($user);
});

it('limits guesses at a reset token', function () {
    $user = User::factory()->create();

    foreach (range(1, 6) as $i) {
        $this->post(route('password.update'), [
            'token' => "guess-{$i}",
            'email' => $user->email,
            'password' => 'another-password',
            'password_confirmation' => 'another-password',
        ])->assertSessionHasErrors('email');
    }

    $this->post(route('password.update'), [
        'token' => 'guess-7',
        'email' => $user->email,
        'password' => 'another-password',
        'password_confirmation' => 'another-password',
    ])->assertSessionHas('errors', fn ($errors) => str_contains(implode(' ', $errors->all()), 'Too many attempts'));
});

it('limits guesses at the password on the confirm-password screen', function () {
    $user = User::factory()->create();

    foreach (range(1, 6) as $i) {
        $this->actingAs($user)
            ->post(route('password.confirm.store'), ['password' => "guess-{$i}"])
            ->assertSessionHasErrors('password');
    }

    $this->actingAs($user)
        ->post(route('password.confirm.store'), ['password' => 'password'])
        ->assertSessionHas('errors', fn ($errors) => str_contains(implode(' ', $errors->all()), 'Too many attempts'));
});

it('limits sign-in attempts from one address across many accounts', function () {
    foreach (range(1, 30) as $i) {
        $this->post(route('login.store'), ['email' => "user{$i}@example.com", 'password' => 'wrong']);
    }

    $user = User::factory()->create();

    $this->post(route('login.store'), ['email' => $user->email, 'password' => 'password']);

    $this->assertGuest();
});

it('answers "forgot password" the same way whether or not the address has an account', function () {
    Notification::fake();

    $user = User::factory()->create();

    $known = $this->from(route('password.request'))->post(route('password.email'), ['email' => $user->email]);
    $unknown = $this->from(route('password.request'))->post(route('password.email'), ['email' => 'nobody@example.com']);

    $unknown->assertSessionHasNoErrors()->assertRedirect(route('password.request'));

    expect($unknown->getSession()->get('status'))->toBe($known->getSession()->get('status'))
        ->and($unknown->getSession()->get('status'))->not->toBeNull();

    Notification::assertSentTo($user, ResetPassword::class);
});

// ── Turnstile ──────────────────────────────────────────────────────────────

it('gives the pages the site key only while Turnstile is on', function () {
    $this->get(route('register'))
        ->assertInertia(fn (AssertableInertia $page) => $page->where('turnstileSiteKey', null));

    turnstileOn();

    $this->get(route('register'))
        ->assertInertia(fn (AssertableInertia $page) => $page->where('turnstileSiteKey', 'site-key'));

    $this->get(route('password.request'))
        ->assertInertia(fn (AssertableInertia $page) => $page->where('turnstileSiteKey', 'site-key'));
});

it('refuses to register without a Turnstile token when it is on', function () {
    turnstileOn();
    Http::fake();

    $this->post(route('register.store'), registration())->assertSessionHasErrors('email');

    expect(User::query()->count())->toBe(0);
    Http::assertNothingSent();
});

it('refuses to register with a token Cloudflare does not accept', function () {
    turnstileOn();
    Http::fake(['challenges.cloudflare.com/*' => Http::response(['success' => false, 'error-codes' => ['invalid-input-response']])]);

    $this->post(route('register.store'), registration([Turnstile::FIELD => 'forged']))
        ->assertSessionHasErrors('email');

    expect(User::query()->count())->toBe(0);
});

it('refuses to register when Cloudflare cannot be reached', function () {
    turnstileOn();
    Http::fake(['challenges.cloudflare.com/*' => Http::response('', 503)]);

    $this->post(route('register.store'), registration([Turnstile::FIELD => 'token']))
        ->assertSessionHasErrors('email');

    expect(User::query()->count())->toBe(0);
});

it('registers with a token Cloudflare accepts, sending it the secret and the token', function () {
    turnstileOn();
    Http::fake(['challenges.cloudflare.com/*' => Http::response(['success' => true])]);

    $this->post(route('register.store'), registration([Turnstile::FIELD => 'good-token']))
        ->assertSessionHasNoErrors();

    $this->assertAuthenticated();

    Http::assertSent(fn (HttpRequest $request) => $request->url() === 'https://challenges.cloudflare.com/turnstile/v0/siteverify'
        && $request['secret'] === 'secret-key'
        && $request['response'] === 'good-token');
});

it('asks for the Turnstile token before sending a reset link', function () {
    turnstileOn();
    Notification::fake();
    Http::fake(['challenges.cloudflare.com/*' => Http::response(['success' => true])]);

    $user = User::factory()->create();

    $this->post(route('password.email'), ['email' => $user->email])->assertSessionHasErrors('email');
    Notification::assertNothingSent();

    $this->post(route('password.email'), ['email' => $user->email, Turnstile::FIELD => 'good-token'])
        ->assertSessionHasNoErrors();
    Notification::assertSentTo($user, ResetPassword::class);
});

it('leaves the forms alone while Turnstile is off', function () {
    Http::fake();

    $this->post(route('register.store'), registration())->assertSessionHasNoErrors();

    $this->assertAuthenticated();
    Http::assertNothingSent();
});
