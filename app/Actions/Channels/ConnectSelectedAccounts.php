<?php

namespace App\Actions\Channels;

use App\Connectors\ConnectorCatalog;
use App\Connectors\Exceptions\ConnectorDisabled;
use App\Connectors\Exceptions\InvalidInput;
use App\Connectors\Runtime\ConnectorException;
use App\Connectors\Runtime\ConnectorRegistry;
use App\Entitlements\Entitlements;
use App\Entitlements\Limit;
use App\Enums\TeamPermission;
use App\Exceptions\ConnectorNotInPlan;
use App\Exceptions\EntitlementException;
use App\Models\Channel;
use App\Models\Team;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

/**
 * The second half of a connect that returned several accounts: turn the
 * ones the person chose into channels. All of them, or none.
 *
 * What the browser sends is only a list of account IDs. Each is looked up
 * in the stored selection; an ID that is not in it is refused, so nobody
 * can connect an account the sign-in did not return.
 */
class ConnectSelectedAccounts
{
    public function __construct(
        private ConnectorRegistry $registry,
        private ConnectorCatalog $catalog,
        private Entitlements $entitlements,
        private SaveConnectedAccount $save,
    ) {}

    /**
     * @param  list<string>  $externalIds  The chosen accounts, by the ID the platform gives them.
     * @return list<Channel>
     *
     * @throws AuthorizationException
     * @throws ConnectorException
     * @throws EntitlementException
     */
    public function handle(Team $team, User $user, AccountSelection $selection, array $externalIds): array
    {
        // Checked again: the role or the plan may have changed while the person was choosing.
        Gate::forUser($user)->authorize('workspace', [TeamPermission::ConnectChannels, $team]);

        if ($selection->teamId !== $team->id || $selection->userId !== $user->id || $selection->isExpired()) {
            throw new InvalidInput('This list of accounts has expired. Start connecting again.', 'accounts', 'selection_expired');
        }

        $platform = $selection->platform;
        $name = $this->catalog->get($platform)->name ?? $platform;

        match ($this->registry->availability($team, $platform)) {
            ConnectorRegistry::UNAVAILABLE => throw new ConnectorDisabled($name),
            ConnectorRegistry::NOT_IN_PLAN => throw new ConnectorNotInPlan($platform, $name),
            default => null,
        };

        $chosen = [];

        foreach (array_values(array_unique($externalIds)) as $externalId) {
            $chosen[] = $selection->account($externalId)
                ?? throw new InvalidInput('Choose from the accounts in the list.', 'accounts', 'unknown_account');
        }

        if ($chosen === []) {
            throw new InvalidInput('Choose at least one account to connect.', 'accounts', 'nothing_chosen');
        }

        return DB::transaction(function () use ($team, $user, $selection, $platform, $chosen) {
            Team::query()->whereKey($team->id)->lockForUpdate()->first();

            $new = 0;

            foreach ($chosen as $account) {
                $existing = $this->save->existing($team, $platform, $account->profile->externalId);

                if ($existing === null || $existing->disconnected_at !== null) {
                    $new++;
                }
            }

            if ($new > 0) {
                // The whole choice must fit, so it never ends half connected.
                $this->entitlements->forget($team);
                $this->entitlements->for($team)->ensure(Limit::Channels, $new);
            }

            $channels = [];

            foreach ($chosen as $account) {
                $channels[] = $this->save->handle($team, $user, $platform, $selection->appId, $account, signIn: $selection->accounts);
            }

            return $channels;
        });
    }
}
