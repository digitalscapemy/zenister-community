<?php

namespace App\Connectors\Runtime;

use App\Connectors\ConnectorApps;
use App\Connectors\Manifest\Manifest;
use App\Models\Channel;
use App\Models\ChannelCredential;
use App\Models\ConnectorApp;
use App\Tenancy\WorkspaceScope;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Collection;

/**
 * The bridge between the database and the connectors: reads a channel's
 * encrypted tokens and its developer app into a ChannelContext, and writes
 * new tokens back. Connectors themselves never touch the database.
 *
 * Sibling channels: some platforms hand out ONE set of tokens for a
 * sign-in, and every account chosen from it (LinkedIn Pages, Tumblr blogs,
 * Google locations) is stored with its own copy. The copies carry the same
 * `grant_key`, so a refresh can lock and rewrite all of them at once: a
 * refresh token that rotates is never left behind in a sibling's row.
 */
class ChannelContexts
{
    public function __construct(private ConnectorApps $apps) {}

    /**
     * The context for a channel, with the tokens exactly as stored. To be
     * sure the token is still valid, use RefreshChannelToken::freshContext().
     */
    public function for(Channel $channel, ?ChannelCredential $credential = null): ChannelContext
    {
        $credential ??= $channel->credential;

        return new ChannelContext(
            $channel,
            $credential === null ? new TokenSet : self::tokens($credential),
            $this->app($channel->platform, $channel->connectorApp),
        );
    }

    /**
     * Credentials of the developer app: the given one (the app that issued
     * a channel's tokens, or a Mastodon server's app), else the platform's
     * active app. A server app also carries the admin's platform defaults.
     */
    public function app(string $platform, ?ConnectorApp $app = null): AppCredentials
    {
        $values = $this->apps->credentials($platform);

        if ($app !== null && $app->instance_host !== null) {
            $values = [...$values, ...($app->credentials ?? []), 'instance_host' => $app->instance_host];
        } elseif ($app !== null) {
            $values = [...$values, ...($app->credentials ?? [])];
        }

        return new AppCredentials(
            $platform,
            $values,
            $app->id ?? $this->apps->activeApp($platform)?->id,
            $this->apps->connector($platform)->api_version,
        );
    }

    /**
     * Save a channel's tokens (encrypted by the model's casts) and plan the
     * next proactive refresh.
     */
    public function store(Channel $channel, TokenSet $tokens, Manifest $manifest): ChannelCredential
    {
        $credential = ChannelCredential::query()->firstOrNew(['channel_id' => $channel->id]);

        $credential->fill([
            'access_token' => $tokens->accessToken,
            'refresh_token' => $tokens->refreshToken,
            'extra' => $tokens->extra === [] ? null : $tokens->extra,
            'expires_at' => $tokens->expiresAt,
            'refresh_expires_at' => $tokens->refreshExpiresAt,
            'refreshable' => $tokens->refreshable,
            'next_refresh_at' => $tokens->refreshable
                ? ($tokens->refreshAt ?? $tokens->expiresAt?->subSeconds($manifest->refreshMarginSeconds()))
                : null,
            'grant_key' => self::grantKey($channel->platform, $tokens),
            'version' => $credential->exists ? $credential->version + 1 : 1,
            'refresh_failures' => 0,
            'last_refresh_error' => null,
            'last_refreshed_at' => $credential->exists ? now() : null,
        ])->save();

        $channel->setRelation('credential', $credential);

        return $credential;
    }

    /**
     * What tells two stored copies of the same tokens apart from two
     * different grants: a keyed fingerprint of the refresh token, or of the
     * access token when there is none. Null when there is no token at all.
     */
    public static function grantKey(string $platform, TokenSet $tokens): ?string
    {
        $token = $tokens->refreshToken ?? $tokens->accessToken;

        return $token === null || $token === ''
            ? null
            : hash_hmac('sha256', $platform."\n".$token, (string) config('app.key'));
    }

    /**
     * The credentials of a channel and of its siblings (the channels that
     * hold the same tokens), locked for a refresh. Always in the same
     * order, so two workers that start from different siblings queue up
     * instead of deadlocking. Call inside a transaction.
     *
     * @return Collection<int, ChannelCredential>
     */
    public function lockGroup(string $channelId): Collection
    {
        // The key can change while this worker waits for the locks (a sibling's refresh rewrote the group): look again.
        for ($try = 0; $try < 3; $try++) {
            $key = ChannelCredential::query()->whereKey($channelId)->value('grant_key');

            $group = ChannelCredential::query()
                ->when($key === null, fn ($query) => $query->whereKey($channelId), fn ($query) => $query->where('grant_key', $key))
                ->orderBy('channel_id')
                ->lockForUpdate()
                ->get();

            $own = $group->firstWhere('channel_id', $channelId);

            if ($own === null && $key === null) {
                return $group;
            }

            if ($own !== null && $own->grant_key === $key) {
                return $group;
            }
        }

        return ChannelCredential::query()->whereKey($channelId)->lockForUpdate()->get();
    }

    /**
     * Other live channels that hold the same tokens as this one.
     *
     * @return Collection<int, ChannelCredential>
     */
    public function siblings(ChannelCredential $credential): Collection
    {
        if ($credential->grant_key === null) {
            return new Collection;
        }

        return ChannelCredential::query()
            ->where('grant_key', $credential->grant_key)
            ->where('channel_id', '!=', $credential->channel_id)
            // The same sign-in can serve channels of more than one workspace: look past the request's own.
            ->whereHas('channel', fn ($query) => $query->withoutGlobalScope(WorkspaceScope::class)->whereNull('disconnected_at'))
            ->orderBy('channel_id')
            ->get();
    }

    /**
     * Give sibling credentials the tokens a refresh just stored for one of
     * them. Each keeps its own `extra`; everything the platform rotates is
     * copied.
     *
     * @param  iterable<ChannelCredential>  $siblings
     */
    public function share(ChannelCredential $from, iterable $siblings): void
    {
        foreach ($siblings as $sibling) {
            if ($sibling->channel_id === $from->channel_id) {
                continue;
            }

            $sibling->forceFill([
                'access_token' => $from->access_token,
                'refresh_token' => $from->refresh_token,
                'expires_at' => $from->expires_at,
                'refresh_expires_at' => $from->refresh_expires_at,
                'refreshable' => $from->refreshable,
                'next_refresh_at' => $from->next_refresh_at,
                'grant_key' => $from->grant_key,
                'version' => $sibling->version + 1,
                'refresh_failures' => 0,
                'last_refresh_error' => null,
                'last_refreshed_at' => now(),
            ])->save();
        }
    }

    public static function tokens(ChannelCredential $credential): TokenSet
    {
        return new TokenSet(
            accessToken: $credential->access_token,
            refreshToken: $credential->refresh_token,
            expiresAt: $credential->expires_at === null ? null : CarbonImmutable::instance($credential->expires_at),
            refreshExpiresAt: $credential->refresh_expires_at === null ? null : CarbonImmutable::instance($credential->refresh_expires_at),
            extra: $credential->extra ?? [],
            refreshable: $credential->refreshable,
            refreshAt: $credential->next_refresh_at === null ? null : CarbonImmutable::instance($credential->next_refresh_at),
        );
    }
}
