<?php

namespace App\Actions\Channels;

use App\Audit\Audit;
use App\Connectors\Runtime\ChannelContexts;
use App\Connectors\Runtime\ConnectorException;
use App\Connectors\Runtime\ConnectorRegistry;
use App\Entitlements\Entitlements;
use App\Enums\ChannelStatus;
use App\Models\Channel;
use App\Webhooks\WebhookEvents;

/**
 * Disconnect a channel: ask the platform to forget the tokens (best
 * effort), delete them here, and keep the channel row for its history.
 * Sibling channels that hold the same tokens keep working: only this
 * channel's copy is deleted.
 */
class DisconnectChannel
{
    public function __construct(
        private ConnectorRegistry $registry,
        private ChannelContexts $contexts,
        private Entitlements $entitlements,
    ) {}

    public function handle(Channel $channel): void
    {
        if ($channel->disconnected_at !== null) {
            return;
        }

        // Not while another connected channel holds the same tokens (a sibling from the
        // same sign-in): revoking them would cut that channel off too.
        if ($channel->credential !== null && $this->registry->has($channel->platform)
            && $this->contexts->siblings($channel->credential)->isEmpty()) {
            try {
                $this->registry->get($channel->platform)->auth()->revoke($this->contexts->for($channel));
            } catch (ConnectorException) {
                // The platform not answering must never keep the tokens here.
            }
        }

        $channel->credential()->delete();
        $channel->unsetRelation('credential');

        $channel->forceFill([
            'status' => ChannelStatus::Disconnected,
            'status_reason' => null,
            'disconnected_at' => now(),
        ])->save();

        $this->entitlements->forget($channel->team_id);

        Audit::record('channel.disconnected', $channel, ['platform' => $channel->platform], $channel->team, $channel->name);

        app(WebhookEvents::class)->channelDisconnected($channel, auth()->check() ? 'member' : 'platform');
    }
}
