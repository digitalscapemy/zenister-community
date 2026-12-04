<?php

namespace App\Connectors\Contracts;

use App\Connectors\Inbox\InboxEvent;
use App\Connectors\Runtime\ChannelContext;
use App\Connectors\Runtime\ConnectorException;

/**
 * An InboxSource whose platform pushes new items to Zenister. The HTTP
 * side (signature, handshake) is the webhook controller's; the connector
 * reads the verified payload.
 */
interface InboxWebhooks
{
    /**
     * Turn a verified payload into events. Pure: no IO. Anything the
     * connector does not understand is left out.
     *
     * @param  array<string, mixed>  $payload
     * @return list<InboxEvent>
     */
    public function parseWebhook(array $payload): array;

    /**
     * Ask the platform to send this channel's events to the app's webhook.
     * Safe to repeat. A platform that needs no per-account step does nothing.
     *
     * @throws ConnectorException
     */
    public function subscribeWebhook(ChannelContext $ctx): void;
}
