<?php

namespace App\Connectors\Contracts;

use App\Connectors\Runtime\ChannelContext;
use App\Connectors\Runtime\ConnectAttempt;
use App\Connectors\Runtime\ConnectChallenge;
use App\Connectors\Runtime\ConnectedAccount;
use App\Connectors\Runtime\ConnectorException;
use App\Connectors\Runtime\TokenSet;

/**
 * Connecting a channel and keeping its credentials alive. One shape for all
 * five methods: OAuth 2, OAuth 2 + PKCE, typed credentials, OAuth per
 * server, and shared bot + one-time code.
 *
 * SEVERAL ACCOUNTS FROM ONE SIGN-IN (Pages, blogs, channels, locations):
 * return every candidate from `finish()`, each as its own ConnectedAccount
 * with its own ChannelProfile (a stable, non-empty `externalId`, a name, and
 * a handle and avatar when the platform has them), its `kind`, and the
 * TokenSet that channel will use. The framework does the rest:
 *
 *   - exactly one account     it becomes a channel right away;
 *   - more than one           they are kept on the server for 15 minutes
 *                             (encrypted, bound to the user, the workspace
 *                             and this attempt) and the person picks on the
 *                             "Choose accounts to connect" screen, within
 *                             the plan's remaining channel limit; only names
 *                             and pictures reach the browser, never tokens;
 *   - a reconnect             the account whose `externalId` equals the
 *                             channel's is taken and the screen is skipped;
 *                             if it is not among them the person is told
 *                             they signed in to a different account;
 *   - none                    throw InvalidInput with a sentence that says
 *                             what is missing ("this login manages no
 *                             Pages"); an empty list becomes a generic error.
 *
 * Do not pick, filter by "already connected" or store anything yourself.
 * Accounts with the same `externalId` are shown once. To show the screen
 * even for a single account, also implement AlwaysChoosesAccounts.
 * See App\Actions\Channels\FinishConnect and ConnectSelectedAccounts.
 */
interface AuthFlow
{
    /**
     * Laravel validation rules for what the person types before starting
     * (a server, a handle and app password, a site URL). Empty for plain
     * OAuth.
     *
     * @return array<string, mixed>
     */
    public function inputRules(): array;

    /**
     * Begin. Answers what happens next: nothing (finish now), a redirect to
     * the platform, or a one-time code to show.
     *
     * @throws ConnectorException
     */
    public function start(ConnectAttempt $attempt): ConnectChallenge;

    /**
     * Finish: turn the callback (or the typed credentials, or the seen
     * code) into the accounts the person gave access to, each with its
     * tokens. `$attempt->pending` is what `start()` asked to keep.
     *
     * @param  array<string, mixed>  $callback  Query of the OAuth callback; empty for the other methods.
     * @return list<ConnectedAccount>
     *
     * @throws ConnectorException InvalidInput for wrong credentials, ConnectPending while a code is not seen yet.
     */
    public function finish(ConnectAttempt $attempt, array $callback): array;

    /**
     * Exchange the channel's refresh token for new tokens. Only called when
     * the stored TokenSet is `refreshable`, and always under the channel's
     * refresh lock.
     *
     * @throws ConnectorException AuthExpired when the refresh token is dead; anything else keeps the channel as it is.
     */
    public function refresh(ChannelContext $ctx): TokenSet;

    /**
     * Tell the platform to forget the channel's tokens. Best effort: a
     * failure never blocks a disconnect.
     *
     * @throws ConnectorException
     */
    public function revoke(ChannelContext $ctx): void;
}
