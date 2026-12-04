<?php

namespace App\Mcp\Http;

use App\Http\Controllers\Controller;
use App\Mcp\OAuth\ConnectedApps;
use App\Models\User;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Settings, "Connected apps": the agents and apps the signed-in person let
 * into their workspaces, and the button that takes one out again. These
 * are a person's own connections, so there is no workspace in the URL.
 */
class ConnectedAppsController extends Controller
{
    public function index(Request $request, ConnectedApps $apps): Response
    {
        /** @var User $user */
        $user = $request->user();

        return Inertia::render('settings/connected-apps', [
            'apps' => $apps->for($user),
            'serverUrl' => route('mcp'),
        ]);
    }

    public function destroy(Request $request, ConnectedApps $apps): RedirectResponse
    {
        /** @var User $user */
        $user = $request->user();

        $client = $request->route('client');
        abort_unless(is_string($client) && preg_match('/^[0-9a-f-]{36}$/i', $client) === 1, 404);

        $input = $request->validate(['workspace' => ['nullable', 'integer']]);

        $revoked = $apps->revoke($user, $client, isset($input['workspace']) ? (int) $input['workspace'] : null);

        abort_if($revoked === 0, 404);

        Inertia::flash('toast', ['type' => 'success', 'message' => 'Disconnected. That app can no longer use Zenister for you.']);

        return back();
    }
}
