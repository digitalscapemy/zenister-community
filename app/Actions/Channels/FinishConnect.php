<?php

namespace App\Actions\Channels;

use App\Connectors\ConnectorCatalog;
use App\Connectors\Contracts\AlwaysChoosesAccounts;
use App\Connectors\Exceptions\ConnectorDisabled;
use App\Connectors\Exceptions\InvalidInput;
use App\Connectors\Exceptions\PermanentError;
use App\Connectors\Runtime\ChannelContexts;
use App\Connectors\Runtime\ConnectAttempt;
use App\Connectors\Runtime\ConnectedAccount;
use App\Connectors\Runtime\ConnectorException;
use App\Connectors\Runtime\ConnectorRegistry;
use App\Connectors\Runtime\PendingConnect;
use App\Enums\TeamPermission;
use App\Exceptions\ConnectorNotInPlan;
use App\Exceptions\EntitlementException;
use App\Models\Channel;
use App\Models\ConnectorApp;
use App\Models\Team;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\Gate;

/**
 * Finish a connect: let the connector turn the callback (or the typed
 * credentials, or the seen code) into accounts. One account is saved as a
 * channel right away; several are kept on the server (AccountSelections)
 * until the person has chosen on the "Choose accounts to connect" screen.
 */
class FinishConnect
{
    public function __construct(
        private ConnectorRegistry $registry,
        private ConnectorCatalog $catalog,
        private ChannelContexts $contexts,
        private SaveConnectedAccount $save,
        private AccountSelections $selections,
    ) {}

    /**
     * @param  array<string, mixed>  $callback  Query of the OAuth callback; empty for the other methods.
     * @param  ConnectAttempt|null  $attempt  The attempt from StartConnect when finishing in the same request (it carries what the person typed).
     *
     * @throws AuthorizationException
     * @throws ConnectorException
     * @throws EntitlementException
     */
    public function handle(Team $team, User $user, PendingConnect $pending, array $callback = [], ?ConnectAttempt $attempt = null): ConnectResult
    {
        // Checked again: the role or the plan may have changed while the person was away.
        Gate::forUser($user)->authorize('workspace', [TeamPermission::ConnectChannels, $team]);

        $platform = $pending->platform;
        $name = $this->catalog->get($platform)->name ?? $platform;

        match ($this->registry->availability($team, $platform)) {
            ConnectorRegistry::UNAVAILABLE => throw new ConnectorDisabled($name),
            ConnectorRegistry::NOT_IN_PLAN => throw new ConnectorNotInPlan($platform, $name),
            default => null,
        };

        $auth = $this->registry->get($platform)->auth();

        $attempt ??= new ConnectAttempt(
            platform: $platform,
            app: $this->contexts->app($platform, $pending->appId === null ? null : ConnectorApp::query()->find($pending->appId)),
            redirectUri: StartConnect::redirectUri($platform),
            state: $pending->state,
            scopes: $pending->scopes,
            pending: $pending->pending,
        );

        $accounts = $this->distinct($auth->finish($attempt, $callback));

        if ($accounts === []) {
            throw new PermanentError("{$name} did not tell us which account this is, so nothing was connected.", 'no_account');
        }

        // A reconnect is about one known account: it never asks to choose.
        if ($pending->channelId !== null) {
            $account = $this->sameAccount($accounts, $name, $pending, $team);

            // Sibling channels that shared this one's old tokens get their new ones from the same sign-in.
            return ConnectResult::connected($this->save->handle($team, $user, $platform, $attempt->app->appId, $account, $pending->channelId, $accounts));
        }

        if (count($accounts) === 1 && ! $auth instanceof AlwaysChoosesAccounts) {
            return ConnectResult::connected($this->save->handle($team, $user, $platform, $attempt->app->appId, $accounts[0]));
        }

        // Said now rather than after the person has chosen.
        foreach ($accounts as $account) {
            $this->save->ensureCanPublish($platform, $account);
        }

        return ConnectResult::choose($this->selections->put($team, $user, $pending, $accounts));
    }

    /**
     * The accounts that say who they are, each once.
     *
     * @param  list<ConnectedAccount>  $accounts
     * @return list<ConnectedAccount>
     */
    private function distinct(array $accounts): array
    {
        $distinct = [];

        foreach ($accounts as $account) {
            if ($account->profile->externalId !== '') {
                $distinct[$account->profile->externalId] ??= $account;
            }
        }

        return array_values($distinct);
    }

    /**
     * The account of the channel being reconnected, among what the sign-in returned.
     *
     * @param  list<ConnectedAccount>  $accounts
     */
    private function sameAccount(array $accounts, string $name, PendingConnect $pending, Team $team): ConnectedAccount
    {
        $externalId = Channel::query()->where('team_id', $team->id)->whereKey($pending->channelId)->value('external_id');

        foreach ($accounts as $account) {
            if ($account->profile->externalId === $externalId) {
                return $account;
            }
        }

        throw new InvalidInput("You signed in to a different {$name} account. Sign in to the account this channel belongs to.", reason: 'account_mismatch');
    }
}
