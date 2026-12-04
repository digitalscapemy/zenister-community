<?php

namespace App\Actions\Channels;

use App\Audit\Audit;
use App\Connectors\Exceptions\InvalidInput;
use App\Connectors\Runtime\ChannelContexts;
use App\Connectors\Runtime\ConnectedAccount;
use App\Connectors\Runtime\ConnectorRegistry;
use App\Entitlements\Entitlements;
use App\Entitlements\Limit;
use App\Enums\ChannelStatus;
use App\Exceptions\EntitlementException;
use App\Models\Channel;
use App\Models\ChannelCredential;
use App\Models\Team;
use App\Models\User;
use App\Webhooks\WebhookEvents;
use Illuminate\Support\Facades\DB;

/**
 * Save one account of a finished sign-in as a channel with its encrypted
 * tokens: a new channel, a reconnect of a live one, or the return of one
 * that was disconnected. Shared by a plain connect and by the "Choose
 * accounts to connect" screen.
 */
class SaveConnectedAccount
{
    public function __construct(
        private ConnectorRegistry $registry,
        private Entitlements $entitlements,
        private ChannelContexts $contexts,
    ) {}

    /**
     * @param  string|null  $appId  The developer app that issued the tokens (`connector_apps.id`).
     * @param  string|null  $channelId  The channel being reconnected, when the person asked for that one.
     * @param  list<ConnectedAccount>  $signIn  Every account the same sign-in returned. When this save replaces tokens the channel shared with sibling channels, the siblings found here get their new tokens too.
     *
     * @throws InvalidInput
     * @throws EntitlementException
     */
    public function handle(Team $team, User $user, string $platform, ?string $appId, ConnectedAccount $account, ?string $channelId = null, array $signIn = []): Channel
    {
        $this->ensureCanPublish($platform, $account);

        return DB::transaction(function () use ($team, $user, $platform, $appId, $account, $channelId, $signIn) {
            // One connect at a time per workspace, so two cannot both take the last free slot.
            Team::query()->whereKey($team->id)->lockForUpdate()->first();

            $channel = $channelId !== null
                ? Channel::query()->where('team_id', $team->id)->whereKey($channelId)->first()
                : null;

            // The same account connected before keeps its channel, even after a disconnect.
            $channel ??= $this->existing($team, $platform, $account->profile->externalId);

            $isNew = $channel === null || $channel->disconnected_at !== null;

            if ($isNew) {
                // Counted now, under the lock. Reconnecting a live channel never needs a free slot.
                $this->entitlements->forget($team);
                $this->entitlements->for($team)->ensure(Limit::Channels);
            }

            $channel ??= new Channel(['team_id' => $team->id, 'platform' => $platform]);

            // The tokens this channel held until now, as siblings from the same sign-in know them.
            $sharedBefore = $channel->exists ? ChannelCredential::query()->whereKey($channel->id)->value('grant_key') : null;

            $profile = $account->profile;

            $channel->fill([
                'connector_app_id' => $appId,
                'external_id' => $profile->externalId,
                'kind' => $account->kind,
                'name' => $profile->name,
                'handle' => $profile->handle,
                'avatar_url' => $profile->avatarUrl,
                'profile_url' => $profile->profileUrl,
                'status' => ChannelStatus::Active,
                'status_reason' => null,
                'scopes' => $account->scopes,
                'metadata' => [...($channel->metadata ?? []), ...$profile->metadata],
                'consecutive_failures' => 0,
                'last_health_check_at' => now(),
                'last_health_error' => null,
                'connected_by' => $user->id,
                'disconnected_at' => null,
            ])->save();

            $credential = $this->contexts->store($channel, $account->tokens, $this->registry->get($platform)->manifest());
            $this->carrySiblings($team, $user, $platform, $appId, $channel, $sharedBefore, $credential, $signIn);
            $this->entitlements->forget($team);

            Audit::record(
                $isNew ? 'channel.connected' : 'channel.reconnected',
                $channel,
                ['platform' => $platform, 'kind' => $account->kind, 'external_id' => $profile->externalId],
                $team,
                $channel->name,
                $user,
            );

            app(WebhookEvents::class)->channelConnected($channel, reconnected: ! $isNew);

            return $channel;
        });
    }

    /**
     * A reconnect gave this channel new tokens. Channels of the workspace
     * that shared its old ones (siblings from one earlier sign-in) would be
     * left with a grant the new sign-in may have replaced, so each sibling
     * whose account this sign-in returned as well takes its new tokens now.
     * A sibling that was waiting for a reconnect is active again; a paused
     * one stays paused.
     *
     * Only former siblings are touched: an account this sign-in happens to
     * reach but that was connected through another one is left alone.
     *
     * @param  list<ConnectedAccount>  $signIn
     */
    private function carrySiblings(Team $team, User $user, string $platform, ?string $appId, Channel $channel, ?string $sharedBefore, ChannelCredential $credential, array $signIn): void
    {
        if ($sharedBefore === null || $sharedBefore === $credential->grant_key || $signIn === []) {
            return;
        }

        $siblings = Channel::query()
            ->where('team_id', $team->id)
            ->where('platform', $platform)
            ->whereKeyNot($channel->id)
            ->connected()
            ->whereHas('credential', fn ($query) => $query->where('grant_key', $sharedBefore))
            ->get();

        foreach ($siblings as $sibling) {
            $account = collect($signIn)->first(fn (ConnectedAccount $candidate) => $candidate->profile->externalId === $sibling->external_id);

            if ($account === null) {
                continue;
            }

            try {
                $this->ensureCanPublish($platform, $account);
            } catch (InvalidInput) {
                continue;
            }

            $this->contexts->store($sibling, $account->tokens, $this->registry->get($platform)->manifest());

            $sibling->forceFill([
                'connector_app_id' => $appId,
                'scopes' => $account->scopes,
                ...($sibling->status === ChannelStatus::ReconnectRequired ? [
                    'status' => ChannelStatus::Active,
                    'status_reason' => null,
                    'consecutive_failures' => 0,
                    'last_health_error' => null,
                ] : []),
            ])->save();

            Audit::record(
                'channel.reconnected',
                $sibling,
                ['platform' => $platform, 'kind' => $sibling->kind, 'external_id' => $sibling->external_id, 'with' => $channel->id],
                $team,
                $sibling->name,
                $user,
            );
        }
    }

    /**
     * The channel this workspace has (or had) for an account; a live one
     * wins over a disconnected one.
     */
    public function existing(Team $team, string $platform, string $externalId): ?Channel
    {
        return Channel::query()
            ->where('team_id', $team->id)
            ->where('platform', $platform)
            ->where('external_id', $externalId)
            ->orderByRaw('disconnected_at is null desc')
            ->latest()
            ->first();
    }

    /**
     * When the platform says which scopes it granted, the ones publishing
     * needs must all be there. Nothing is saved otherwise.
     *
     * @throws InvalidInput
     */
    public function ensureCanPublish(string $platform, ConnectedAccount $account): void
    {
        if ($account->scopes === []) {
            return;
        }

        if (array_diff($this->registry->requiredScopes($platform), $account->scopes) !== []) {
            $name = $this->registry->get($platform)->manifest()->definition->name;

            throw new InvalidInput("{$name} needs every permission on its consent screen. Connect again and allow them all.", reason: 'permission_missing');
        }
    }
}
