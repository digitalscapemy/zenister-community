<?php

namespace App\Http\Controllers\Settings;

use App\Actions\Admin\SignOutUser;
use App\Audit\Audit;
use App\Enums\SocialProvider;
use App\Http\Controllers\Auth\SocialAuthController;
use App\Http\Controllers\Controller;
use App\Http\Requests\Settings\PasswordUpdateRequest;
use App\Http\Requests\Settings\TwoFactorAuthenticationRequest;
use App\Support\AdminTwoFactor;
use Illuminate\Http\RedirectResponse;
use Illuminate\Validation\Rules\Password;
use Inertia\Inertia;
use Inertia\Response;
use Laravel\Fortify\Features;

class SecurityController extends Controller
{
    /**
     * Show the user's security settings page.
     */
    public function edit(TwoFactorAuthenticationRequest $request): Response
    {
        $props = [
            'canManageTwoFactor' => Features::canManageTwoFactorAuthentication(),
            'canManagePasskeys' => Features::canManagePasskeys(),
            'passkeys' => Features::canManagePasskeys()
                ? $request->user()
                    ->passkeys()
                    ->select(['id', 'name', 'credential', 'created_at', 'last_used_at'])
                    ->latest()
                    ->get()
                    ->map(fn ($passkey) => [
                        'id' => $passkey->id,
                        'name' => $passkey->name,
                        'authenticator' => $passkey->authenticator,
                        'created_at_diff' => $passkey->created_at->diffForHumans(),
                        'last_used_at_diff' => $passkey->last_used_at?->diffForHumans(),
                    ])
                    ->values()
                    ->all()
                : [],
            'passwordRules' => Password::defaults()->toPasswordRulesString(),
            'hasPassword' => $request->user()->hasPassword(),
            'connectedAccounts' => $this->connectedAccounts($request),
            // A superadmin who cannot open /admin until they turn two-factor on.
            'adminTwoFactorRequired' => AdminTwoFactor::blocks($request->user()),
        ];

        if (Features::canManageTwoFactorAuthentication()) {
            $request->ensureStateIsValid();

            $props['twoFactorEnabled'] = $request->user()->hasEnabledTwoFactorAuthentication();
            $props['requiresConfirmation'] = Features::optionEnabled(Features::twoFactorAuthentication(), 'confirm');
        }

        return Inertia::render('settings/security', $props);
    }

    /**
     * Update the user's password.
     */
    public function update(PasswordUpdateRequest $request, SignOutUser $sessions): RedirectResponse
    {
        $hadPassword = $request->user()->hasPassword();

        $request->user()->update([
            'password' => $request->password,
        ]);

        // Everybody else who was signed in to this account is signed out,
        // "remember me" cookies included. This session carries on.
        $sessions->endOtherSessions($request->user(), $request->session());

        Audit::record($hadPassword ? 'auth.password.changed' : 'auth.password.set', $request->user(), summary: $request->user()->email);

        // Setting a first password counts as having just confirmed it.
        if (! $hadPassword) {
            $request->session()->passwordConfirmed();
        }

        Inertia::flash('toast', ['type' => 'success', 'message' => $hadPassword ? __('Password updated.') : __('Password set.')]);

        return back();
    }

    /**
     * The Google/GitHub accounts section: every provider that is switched on
     * or still connected, and whether the user may disconnect one.
     *
     * @return array{canDisconnect: bool, status: mixed, providers: list<array{key: string, name: string, available: bool, connected: bool, email: string|null}>}
     */
    private function connectedAccounts(TwoFactorAuthenticationRequest $request): array
    {
        $user = $request->user();
        $identities = $user->socialIdentities()->get()->keyBy(fn ($identity) => $identity->provider->value);

        $providers = [];

        foreach (SocialProvider::cases() as $provider) {
            $identity = $identities->get($provider->value);

            if ($identity === null && ! $provider->isAvailable()) {
                continue;
            }

            $providers[] = [
                'key' => $provider->value,
                'name' => $provider->label(),
                'available' => $provider->isAvailable(),
                'connected' => $identity !== null,
                'email' => $identity?->email,
            ];
        }

        return [
            'canDisconnect' => SocialAuthController::canDisconnect($user),
            'status' => $request->session()->get(SocialAuthController::STATUS),
            'providers' => $providers,
        ];
    }
}
