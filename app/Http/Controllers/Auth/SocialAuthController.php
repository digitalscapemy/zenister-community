<?php

namespace App\Http\Controllers\Auth;

use App\Actions\Fortify\CreateNewUser;
use App\Audit\Audit;
use App\Enums\SocialProvider;
use App\Http\Controllers\Controller;
use App\Http\Middleware\EnsureAccountIsActive;
use App\Models\SocialIdentity;
use App\Models\User;
use Illuminate\Auth\Events\Registered;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Str;
use Inertia\Inertia;
use Laravel\Fortify\Contracts\LoginResponse;
use Laravel\Fortify\Contracts\RegisterResponse;
use Laravel\Fortify\Events\TwoFactorAuthenticationChallenged;
use Laravel\Fortify\Features;
use Laravel\Socialite\Contracts\Provider;
use Laravel\Socialite\Contracts\User as SocialiteUser;
use Laravel\Socialite\Facades\Socialite;
use Laravel\Socialite\Two\AbstractProvider;
use Laravel\Socialite\Two\InvalidStateException;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

/**
 * Sign in, sign up and account linking with Google and GitHub.
 *
 * The rule that matters: a provider account is attached to an existing user
 * only by that user, signed in to the account the way they already could:
 * from settings (Connect), or by logging in right after a provider sign-in
 * that turned out to carry the email address of their account. A matching,
 * verified email address is never enough to get into an existing account:
 * who controls a mailbox at Google or GitHub today is not always who opened
 * the account here (a recycled address, a domain that changed hands).
 */
class SocialAuthController extends Controller
{
    /** Session: the signed-in user asked to connect a provider (set by a CSRF-protected POST). */
    public const LINK_INTENT = 'social.link_intent';

    /** Session: a link that waits until the account's owner has logged in to it. */
    public const PENDING_LINK = 'social.pending_link';

    /** How long a waiting link is kept, in minutes. */
    public const PENDING_LINK_MINUTES = 15;

    /** Session: the workspace invitation the visitor arrived with. */
    public const INVITATION = 'social.invitation';

    /** Session: the result shown in settings → Connected accounts. */
    public const STATUS = 'social_status';

    /**
     * Send a guest to the provider to sign in or sign up.
     */
    public function redirect(Request $request, string $provider): Response
    {
        $provider = $this->provider($provider);

        // A waiting link stays: logging in with the provider the account
        // already has is one of the ways to finish it.
        $request->session()->forget([self::LINK_INTENT, self::INVITATION]);

        $invitation = $request->query('invitation');

        if (is_string($invitation) && $invitation !== '') {
            $request->session()->put(self::INVITATION, Str::limit($invitation, 128, ''));
        }

        return $this->driver($provider)->redirect();
    }

    /**
     * Send the signed-in user to the provider to connect it to their account.
     */
    public function link(Request $request, string $provider): Response
    {
        $provider = $this->provider($provider);

        $request->session()->forget([self::PENDING_LINK, self::INVITATION]);
        $request->session()->put(self::LINK_INTENT, [
            'provider' => $provider->value,
            'user_id' => $request->user()->id,
        ]);

        return Inertia::location($this->driver($provider)->redirect()->getTargetUrl());
    }

    /**
     * Handle the provider sending the visitor back.
     */
    public function callback(Request $request, string $provider): Response
    {
        $provider = $this->provider($provider);
        $session = $request->session();

        $intent = $session->pull(self::LINK_INTENT);
        $invitation = $session->pull(self::INVITATION);

        $user = $request->user();
        $linking = $user instanceof User
            && is_array($intent)
            && ($intent['provider'] ?? null) === $provider->value
            && ($intent['user_id'] ?? null) === $user->id;

        // Signed in already, without having asked to connect anything: change nothing.
        if ($user instanceof User && ! $linking) {
            return to_route('plan.current');
        }

        $fail = fn (string $message): RedirectResponse => $linking
            ? $this->linkResult('error', $message)
            : to_route('login', array_filter(['invitation' => is_string($invitation) ? $invitation : null]))
                ->withErrors(['social' => $message]);

        if ($request->has('error') || ! $request->has('code')) {
            return $fail("{$provider->label()} sign-in was cancelled. Nothing was changed.");
        }

        try {
            $socialUser = $this->driver($provider)->user();
        } catch (InvalidStateException) {
            return $fail('That sign-in attempt expired. Please try again.');
        } catch (Throwable $exception) {
            report($exception);

            return $fail("We could not reach {$provider->label()}. Please try again in a moment.");
        }

        if (blank($socialUser->getId())) {
            return $fail("We could not reach {$provider->label()}. Please try again in a moment.");
        }

        $identity = SocialIdentity::query()
            ->where('provider', $provider->value)
            ->where('provider_user_id', (string) $socialUser->getId())
            ->first();

        if ($linking) {
            return $this->connect($user, $provider, $socialUser, $identity);
        }

        if ($identity !== null) {
            return $this->signIn($request, $identity->user, $fail);
        }

        $email = Str::lower(trim((string) $socialUser->getEmail()));

        if ($email === '') {
            return $fail($provider === SocialProvider::GitHub
                ? 'Your GitHub account has no verified primary email address. Add one on GitHub, or sign up with your email and a password.'
                : "{$provider->label()} did not share an email address. Sign up with your email and a password instead.");
        }

        $verified = $provider->emailIsVerified($socialUser);
        $existing = User::query()->whereRaw('LOWER(email) = ?', [$email])->first();

        if ($existing !== null) {
            // Both sides must have confirmed the address before the accounts are joined.
            if (! $verified || ! $existing->hasVerifiedEmail()) {
                return $fail("An account with this email address already exists. Log in with your password, then connect {$provider->label()} from Settings, Security.");
            }

            if ($existing->socialIdentities()->where('provider', $provider->value)->exists()) {
                return $fail("Your account is connected to a different {$provider->label()} account. Log in with that one, or with your password.");
            }

            if ($existing->isSuspended()) {
                return $fail(EnsureAccountIsActive::MESSAGE);
            }

            // Not signed in, and nothing is attached yet: the link waits in this
            // session until the owner of the account has logged in to it
            // (CompletePendingSocialLink), with everything that takes: password
            // or passkey or the provider they already use, and two-factor.
            $session->put(self::PENDING_LINK, [
                ...$this->identityAttributes($provider, $socialUser),
                'user_id' => $existing->id,
                'expires_at' => now()->addMinutes(self::PENDING_LINK_MINUTES)->getTimestamp(),
            ]);

            return to_route('login', array_filter(['invitation' => is_string($invitation) ? $invitation : null]))
                ->with('status', "You already have a Zenister account with this email address. Log in to it the way you usually do, and {$provider->label()} will be connected to it.");
        }

        // Never open an account on an address the provider has not confirmed:
        // its real owner could later be locked into sharing it with a stranger.
        if (! $verified) {
            return $fail("Your {$provider->label()} email address is not verified. Verify it with {$provider->label()}, or sign up with your email and a password.");
        }

        $name = Str::limit(trim((string) ($socialUser->getName() ?: $socialUser->getNickname() ?: Str::before($email, '@'))), 255, '');

        $user = app(CreateNewUser::class)->store($name, $email, password: null, emailVerified: true, consent: $provider->value);

        self::attach($user, $this->identityAttributes($provider, $socialUser));

        event(new Registered($user));

        Auth::login($user);
        $session->regenerate();

        return app(RegisterResponse::class)->toResponse($request);
    }

    /**
     * Disconnect a provider from the signed-in user.
     */
    public function unlink(Request $request, string $provider): RedirectResponse
    {
        // A provider that was switched off can still be disconnected.
        $provider = SocialProvider::from($provider);
        $user = $request->user();

        $identity = $user->socialIdentities()->where('provider', $provider->value)->first();

        if ($identity === null) {
            return back();
        }

        if (! self::canDisconnect($user)) {
            return $this->linkResult('error', "Set a password or add a passkey first. {$provider->label()} is the only way you can log in right now.", back: true);
        }

        $identity->delete();

        Audit::record('auth.social.unlinked', $user, [
            'provider' => $provider->value,
            'provider_email' => $identity->email,
        ], summary: $user->email, actor: $user);

        return $this->linkResult('success', "{$provider->label()} disconnected.", back: true);
    }

    /**
     * Whether the user would still be able to log in after disconnecting one provider.
     */
    public static function canDisconnect(User $user): bool
    {
        return $user->hasPassword()
            || $user->socialIdentities()->count() > 1
            || (Features::enabled(Features::passkeys()) && $user->passkeys()->exists());
    }

    /**
     * Attach a provider account to a user.
     *
     * @param  array<string, mixed>  $attributes
     */
    public static function attach(User $user, array $attributes): void
    {
        $identity = $user->socialIdentities()->firstOrCreate(
            ['provider' => $attributes['provider']],
            [
                'provider_user_id' => $attributes['provider_user_id'],
                'email' => $attributes['email'] ?? null,
                'avatar_url' => $attributes['avatar_url'] ?? null,
            ],
        );

        if ($identity->wasRecentlyCreated) {
            Audit::record('auth.social.linked', $user, [
                'provider' => $attributes['provider'],
                'provider_email' => $attributes['email'] ?? null,
            ], summary: $user->email, actor: $user);
        }
    }

    /**
     * Connect the provider account to the signed-in user (settings → Connect).
     */
    private function connect(User $user, SocialProvider $provider, SocialiteUser $socialUser, ?SocialIdentity $identity): RedirectResponse
    {
        if ($identity !== null) {
            return $identity->user_id === $user->id
                ? $this->linkResult('success', "{$provider->label()} is already connected.")
                : $this->linkResult('error', "That {$provider->label()} account is already connected to another Zenister account.");
        }

        if ($user->socialIdentities()->where('provider', $provider->value)->exists()) {
            return $this->linkResult('error', "Disconnect your current {$provider->label()} account before connecting another one.");
        }

        self::attach($user, $this->identityAttributes($provider, $socialUser));

        return $this->linkResult('success', "{$provider->label()} connected. You can now log in with it.");
    }

    /**
     * Sign the user in, through the two-factor challenge when they use one.
     *
     * @param  callable(string): RedirectResponse  $fail
     */
    private function signIn(Request $request, User $user, callable $fail): Response
    {
        if ($user->isSuspended()) {
            return $fail(EnsureAccountIsActive::MESSAGE);
        }

        if ($this->needsTwoFactor($user)) {
            // Same hand-off Fortify makes after a correct password.
            $request->session()->put([
                'login.id' => $user->getKey(),
                'login.remember' => false,
            ]);

            TwoFactorAuthenticationChallenged::dispatch($user);

            return to_route('two-factor.login');
        }

        Auth::login($user);
        $request->session()->regenerate();

        return app(LoginResponse::class)->toResponse($request);
    }

    private function needsTwoFactor(User $user): bool
    {
        return Features::enabled(Features::twoFactorAuthentication())
            && $user->hasEnabledTwoFactorAuthentication();
    }

    /**
     * What we keep about a provider account. No tokens.
     *
     * @return array{provider: string, provider_user_id: string, email: string|null, avatar_url: string|null}
     */
    private function identityAttributes(SocialProvider $provider, SocialiteUser $socialUser): array
    {
        $email = Str::lower(trim((string) $socialUser->getEmail()));
        $avatar = (string) $socialUser->getAvatar();

        return [
            'provider' => $provider->value,
            'provider_user_id' => (string) $socialUser->getId(),
            'email' => $email !== '' ? Str::limit($email, 255, '') : null,
            'avatar_url' => Str::startsWith($avatar, 'https://') ? $avatar : null,
        ];
    }

    /**
     * Report the outcome of connecting or disconnecting in settings.
     */
    private function linkResult(string $type, string $message, bool $back = false): RedirectResponse
    {
        return ($back ? back() : to_route('security.edit'))
            ->with(self::STATUS, ['type' => $type, 'message' => $message]);
    }

    /**
     * Resolve a provider that is switched on, or 404.
     */
    private function provider(string $provider): SocialProvider
    {
        $provider = SocialProvider::tryFrom($provider);

        abort_if($provider === null || ! $provider->isAvailable(), 404);

        return $provider;
    }

    /**
     * The Socialite driver, asking only for the scopes we need. The OAuth
     * `state` check stays on: never call `stateless()` here.
     */
    private function driver(SocialProvider $provider): Provider
    {
        $driver = Socialite::driver($provider->value);

        if ($driver instanceof AbstractProvider) {
            $driver->setScopes($provider->scopes());
        }

        return $driver;
    }
}
