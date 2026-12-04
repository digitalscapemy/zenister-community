<?php

use App\Mail\WelcomeMail;
use App\Models\User;
use App\Onboarding\Onboarding;
use Illuminate\Auth\Events\Registered;
use Illuminate\Auth\Events\Verified;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\URL;

beforeEach(fn () => config(['app.name' => 'Zenister']));

it('welcomes a person once their address is verified', function () {
    Mail::fake();

    $user = User::factory()->create();

    event(new Verified($user));

    Mail::assertQueued(WelcomeMail::class, fn (WelcomeMail $mail) => $mail->hasTo($user->email) && $mail->user->is($user));

    expect(app(Onboarding::class)->record($user)->welcomed_at)->not->toBeNull();
});

it('sends the welcome only once', function () {
    Mail::fake();

    $user = User::factory()->create();

    event(new Verified($user));
    event(new Verified($user));
    event(new Registered($user));

    Mail::assertQueued(WelcomeMail::class, 1);
});

it('welcomes somebody who signed up with an address that is already verified', function () {
    Mail::fake();

    $user = User::factory()->create();

    event(new Registered($user));

    Mail::assertQueued(WelcomeMail::class, 1);
});

it('waits with the welcome until an unverified address is verified', function () {
    Mail::fake();

    $user = User::factory()->unverified()->create();

    event(new Registered($user));

    Mail::assertNothingQueued();
});

it('is sent when the link in the verification email is opened', function () {
    Mail::fake();

    $user = User::factory()->unverified()->create();

    $url = URL::temporarySignedRoute(
        'verification.verify',
        now()->addMinutes(60),
        ['id' => $user->id, 'hash' => sha1($user->email)],
    );

    $this->actingAs($user)->get($url)->assertRedirect();

    expect($user->fresh()->hasVerifiedEmail())->toBeTrue();

    Mail::assertQueued(WelcomeMail::class, fn (WelcomeMail $mail) => $mail->hasTo($user->email));
});

it('reads like Zenister and points at Plan', function () {
    config(['site.contact.support' => 'help@zenister.test']);

    $user = User::factory()->create(['name' => 'Aina']);
    $mail = new WelcomeMail($user);

    $mail->assertHasSubject('Welcome to Zenister');
    $mail->assertSeeInHtml('Welcome, Aina');
    $mail->assertSeeInHtml('Open Plan');
    $mail->assertSeeInHtml(route('plan.current'));
    $mail->assertSeeInHtml('help@zenister.test');
    // The Zenister theme, not the framework's default look.
    $mail->assertSeeInHtml('brand-bar', false);
    $mail->assertDontSeeInHtml('Laravel');
});

it('leaves a placeholder support address out of the email', function () {
    config(['site.contact.support' => 'support@example.com']);

    $mail = new WelcomeMail(User::factory()->create());

    $mail->assertDontSeeInHtml('support@example.com');
    $mail->assertDontSeeInHtml('Stuck on something');
});
