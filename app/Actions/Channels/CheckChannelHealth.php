<?php

namespace App\Actions\Channels;

use App\Actions\Engine\RefreshChannelToken;
use App\Connectors\Runtime\ConnectorException;
use App\Connectors\Runtime\ConnectorRegistry;
use App\Connectors\Runtime\ErrorKind;
use App\Enums\ChannelStatus;
use App\Models\Channel;

/**
 * Ask the platform for the channel's live profile. Success refreshes the
 * name and avatar and proves the credentials work; a permanent auth failure
 * turns the channel into "needs reconnect"; anything else is only noted.
 */
class CheckChannelHealth
{
    public function __construct(
        private ConnectorRegistry $registry,
        private RefreshChannelToken $tokens,
    ) {}

    /**
     * @return ConnectorException|null What went wrong, or null when the channel is healthy.
     */
    public function handle(Channel $channel): ?ConnectorException
    {
        if ($channel->disconnected_at !== null || ! $this->registry->has($channel->platform)) {
            return null;
        }

        try {
            $profile = $this->registry->get($channel->platform)->health($this->tokens->freshContext($channel));
        } catch (ConnectorException $e) {
            $channel->refresh();

            $channel->forceFill([
                'last_health_check_at' => now(),
                'last_health_error' => $e->getMessage(),
                'consecutive_failures' => $channel->consecutive_failures + 1,
            ])->save();

            if ($e->kind === ErrorKind::Auth) {
                $channel->markReconnectRequired($e->reason ?? 'token_revoked', $e->getMessage());
            }

            return $e;
        }

        $channel->forceFill([
            'name' => $profile->name,
            'handle' => $profile->handle ?? $channel->handle,
            'avatar_url' => $profile->avatarUrl ?? $channel->avatar_url,
            'profile_url' => $profile->profileUrl ?? $channel->profile_url,
            'metadata' => [...($channel->metadata ?? []), ...$profile->metadata],
            'last_health_check_at' => now(),
            'last_health_error' => null,
            'consecutive_failures' => 0,
        ]);

        // The stored credentials work again (bot added back, password restored).
        if ($channel->status === ChannelStatus::ReconnectRequired) {
            $channel->forceFill(['status' => ChannelStatus::Active, 'status_reason' => null]);
        }

        $channel->save();

        return null;
    }
}
