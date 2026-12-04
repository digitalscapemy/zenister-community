<?php

namespace App\Http\Controllers\Channels;

use App\Actions\Channels\AccountSelection;
use App\Actions\Channels\AccountSelections;
use App\Actions\Channels\ConnectSelectedAccounts;
use App\Connectors\Runtime\ConnectedAccount;
use App\Connectors\Runtime\ConnectorException;
use App\Connectors\Runtime\ConnectorRegistry;
use App\Entitlements\Entitlements;
use App\Entitlements\Limit;
use App\Enums\TeamPermission;
use App\Exceptions\EntitlementException;
use App\Http\Controllers\Controller;
use App\Models\Channel;
use App\Models\Team;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;
use Inertia\Response;

/**
 * "Choose accounts to connect": the step after a sign-in that returned
 * several accounts (Facebook Pages, blogs, business locations).
 *
 *   GET    /{workspace}/channels/choose/{selection}   the screen
 *   POST   /{workspace}/channels/choose/{selection}   connect the chosen accounts
 *   DELETE /{workspace}/channels/choose/{selection}   connect none of them
 *
 * The candidates and their tokens stay on the server (AccountSelections).
 * The page gets names and pictures only, and what it posts back is checked
 * against the stored candidates.
 */
class AccountSelectionController extends Controller
{
    public function __construct(
        private AccountSelections $selections,
        private ConnectorRegistry $registry,
    ) {}

    public function show(Request $request, Entitlements $entitlements): Response|RedirectResponse
    {
        Gate::authorize('workspace', TeamPermission::ConnectChannels);

        $team = $this->team($request);
        $selection = $this->selection($request, $team);

        if ($selection === null) {
            return $this->expired($team);
        }

        $plan = $entitlements->for($team);

        $connected = Channel::query()
            ->where('team_id', $team->id)
            ->where('platform', $selection->platform)
            ->connected()
            ->pluck('external_id')
            ->all();

        return Inertia::render('channels/choose', [
            'selection' => [
                'id' => $selection->id,
                'platform' => $selection->platform,
                'platformName' => $this->registry->get($selection->platform)->manifest()->definition->name,
                'expiresAt' => $selection->expiresAt->toIso8601String(),
            ],
            // Names and pictures only. Tokens never leave the server.
            'accounts' => array_map(fn (ConnectedAccount $account) => [
                'id' => $account->profile->externalId,
                'name' => $account->profile->name,
                'handle' => $account->profile->handle,
                'avatarUrl' => $account->profile->avatarUrl,
                'kind' => $account->kind,
                'connected' => in_array($account->profile->externalId, $connected, true),
            ], $selection->accounts),
            'limit' => [
                'used' => $plan->used(Limit::Channels),
                'allowed' => $plan->limit(Limit::Channels),
                'remaining' => $plan->remaining(Limit::Channels),
            ],
        ]);
    }

    public function store(Request $request, ConnectSelectedAccounts $action): RedirectResponse
    {
        Gate::authorize('workspace', TeamPermission::ConnectChannels);

        $team = $this->team($request);
        $selection = $this->selection($request, $team);

        if ($selection === null) {
            return $this->expired($team);
        }

        $chosen = $request->validate([
            'accounts' => ['required', 'array', 'min:1', 'max:200'],
            'accounts.*' => ['required', 'string', 'max:255', 'distinct'],
        ], [
            'accounts.required' => 'Choose at least one account to connect.',
        ])['accounts'];

        try {
            $channels = $action->handle($team, $request->user(), $selection, array_values($chosen));
        } catch (ConnectorException|EntitlementException $e) {
            return back()->withErrors(['accounts' => $e->getMessage()]);
        }

        // One use: the stored tokens are gone as soon as the channels exist.
        $this->selections->forget($selection->id);

        $names = array_map(fn (Channel $channel) => $channel->name, $channels);

        return to_route('channels')->with(ChannelController::NOTICE, [
            'type' => 'success',
            'message' => count($names) === 1
                ? "{$names[0]} is connected."
                : count($names).' channels are connected: '.implode(', ', $names).'.',
            'platform' => null,
        ]);
    }

    public function destroy(Request $request): RedirectResponse
    {
        Gate::authorize('workspace', TeamPermission::ConnectChannels);

        $team = $this->team($request);
        $selection = $this->selection($request, $team);

        if ($selection !== null) {
            $this->selections->forget($selection->id);
        }

        return to_route('channels');
    }

    private function team(Request $request): Team
    {
        // EnsureTeamMembership has made the workspace in the URL the current one.
        return $request->user()->currentTeam ?? abort(403);
    }

    /**
     * The selection in the URL, only when it is this user's, for this workspace, and still fresh.
     */
    private function selection(Request $request, Team $team): ?AccountSelection
    {
        return $this->selections->find($request->route('selection'), $team, $request->user());
    }

    private function expired(Team $team): RedirectResponse
    {
        return to_route('channels')->with(ChannelController::NOTICE, [
            'type' => 'error',
            'message' => 'That list of accounts has expired. Start connecting again.',
            'platform' => null,
        ]);
    }
}
