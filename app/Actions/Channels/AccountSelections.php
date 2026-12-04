<?php

namespace App\Actions\Channels;

use App\Connectors\Runtime\ConnectedAccount;
use App\Connectors\Runtime\PendingConnect;
use App\Models\Team;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Str;

/**
 * Where the candidates of a sign-in wait while the person chooses: the
 * cache, encrypted with the app key, for AccountSelection::TTL_MINUTES.
 *
 * A selection is bound to the user, the workspace and the connect attempt
 * it came from. The browser only ever holds its random ID, and every read
 * checks the user and the workspace again.
 */
class AccountSelections
{
    private const ID = '/^[A-Za-z0-9]{40}$/';

    /**
     * @param  list<ConnectedAccount>  $accounts
     */
    public function put(Team $team, User $user, PendingConnect $pending, array $accounts): AccountSelection
    {
        $selection = new AccountSelection(
            id: Str::random(40),
            platform: $pending->platform,
            teamId: $team->id,
            userId: $user->id,
            state: $pending->state,
            expiresAt: CarbonImmutable::now()->addMinutes(AccountSelection::TTL_MINUTES),
            accounts: $accounts,
            appId: $pending->appId,
        );

        Cache::put(
            self::key($selection->id),
            Crypt::encryptString((string) json_encode($selection->toArray(), JSON_THROW_ON_ERROR)),
            $selection->expiresAt,
        );

        return $selection;
    }

    /**
     * The selection with this ID, only when it belongs to this user in this
     * workspace and has not expired.
     */
    public function find(mixed $id, Team $team, User $user): ?AccountSelection
    {
        if (! is_string($id) || preg_match(self::ID, $id) !== 1) {
            return null;
        }

        $stored = Cache::get(self::key($id));

        if (! is_string($stored)) {
            return null;
        }

        try {
            $selection = AccountSelection::fromArray(json_decode(Crypt::decryptString($stored), true));
        } catch (DecryptException) {
            return null;
        }

        if ($selection === null || $selection->id !== $id || $selection->isExpired()
            || $selection->teamId !== $team->id || $selection->userId !== $user->id) {
            return null;
        }

        return $selection;
    }

    public function forget(string $id): void
    {
        if (preg_match(self::ID, $id) === 1) {
            Cache::forget(self::key($id));
        }
    }

    private static function key(string $id): string
    {
        return "connect:selection:{$id}";
    }
}
