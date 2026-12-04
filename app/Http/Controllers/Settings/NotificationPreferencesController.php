<?php

namespace App\Http\Controllers\Settings;

use App\Http\Controllers\Controller;
use App\Notifications\NotificationKind;
use App\Notifications\Preferences;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Settings, Notifications: what the signed-in person wants to be told in
 * the app and by email, per kind of notification. Always the person's own
 * preferences; they apply in every workspace.
 */
class NotificationPreferencesController extends Controller
{
    public function edit(Request $request, Preferences $preferences): Response
    {
        $chosen = $preferences->for($request->user());

        return Inertia::render('settings/notifications', [
            'kinds' => array_map(fn (NotificationKind $kind) => [
                'kind' => $kind->value,
                'group' => $kind->group(),
                'label' => $kind->label(),
                'description' => $kind->description(),
                // What exists for this kind at all, and what may not be switched off.
                'has_in_app' => $kind->inApp(),
                'has_email' => $kind->byEmail(),
                'email_locked' => $kind->emailLocked(),
                'in_app' => $chosen[$kind->value]['in_app'],
                'email' => $chosen[$kind->value]['email'],
            ], NotificationKind::cases()),
        ]);
    }

    public function update(Request $request, Preferences $preferences): RedirectResponse
    {
        $kinds = array_column(NotificationKind::cases(), 'value');

        $validated = $request->validate([
            // Only kinds that exist: any other key is refused.
            'preferences' => ['required', 'array:'.implode(',', $kinds)],
            'preferences.*' => ['array:in_app,email'],
            'preferences.*.in_app' => ['sometimes', 'boolean'],
            'preferences.*.email' => ['sometimes', 'boolean'],
        ]);

        /** @var array<string, array{in_app?: bool, email?: bool}> $choices */
        $choices = array_map(
            fn (array $choice) => array_map(fn ($on) => filter_var($on, FILTER_VALIDATE_BOOLEAN), $choice),
            $validated['preferences'],
        );

        $preferences->save($request->user(), $choices);

        Inertia::flash('toast', ['type' => 'success', 'message' => 'Notification preferences saved.']);

        return to_route('notification-preferences.edit');
    }
}
