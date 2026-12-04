<?php

namespace App\Http\Controllers\Settings;

use App\Actions\Account\DeleteAccount;
use App\Actions\Account\RequestDataExport;
use App\Http\Controllers\Controller;
use App\Http\Requests\Settings\ProfileDeleteRequest;
use App\Http\Requests\Settings\ProfileUpdateRequest;
use Illuminate\Contracts\Auth\MustVerifyEmail;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Inertia\Inertia;
use Inertia\Response;

class ProfileController extends Controller
{
    /**
     * Show the user's profile settings page.
     */
    public function edit(Request $request, RequestDataExport $exports): Response
    {
        return Inertia::render('settings/profile', [
            'mustVerifyEmail' => $request->user() instanceof MustVerifyEmail,
            // Decides how "Delete account" is confirmed: password, or typing the email.
            'hasPassword' => $request->user()->hasPassword(),
            // "Your data": the newest export and whether another can be asked for.
            'dataExport' => DataExportController::summary($request->user(), $exports),
            'status' => $request->session()->get('status'),
        ]);
    }

    /**
     * Update the user's profile information.
     */
    public function update(ProfileUpdateRequest $request): RedirectResponse
    {
        $request->user()->fill($request->validated());

        if ($request->user()->isDirty('email')) {
            // The email address is where password resets go: changing it is as
            // sensitive as changing the password, so it takes a password that
            // was confirmed recently. Nothing is saved until then.
            if ($this->passwordConfirmationIsDue($request)) {
                return redirect()->guest(route('password.confirm'));
            }

            $request->user()->email_verified_at = null;
        }

        $request->user()->save();

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Profile updated.')]);

        return to_route('profile.edit');
    }

    /**
     * Whether the account has a password that was not confirmed recently
     * (the same rule as the `password.confirm` middleware; accounts that
     * sign in with Google or GitHub only have none to confirm).
     */
    private function passwordConfirmationIsDue(Request $request): bool
    {
        if (! $request->user()->hasPassword()) {
            return false;
        }

        $confirmedAt = (int) $request->session()->get('auth.password_confirmed_at', 0);

        return (time() - $confirmedAt) > (int) config('auth.password_timeout', 10800);
    }

    /**
     * Delete the user's profile.
     */
    public function destroy(ProfileDeleteRequest $request, DeleteAccount $deleteAccount): RedirectResponse
    {
        $user = $request->user();

        Auth::logout();

        // Removes or anonymises everything personal (App\Actions\Account\DeleteAccount).
        $deleteAccount->handle($user);

        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return redirect('/');
    }
}
