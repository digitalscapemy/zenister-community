<?php

namespace App\Connectors\Contracts;

use App\Connectors\Manifest\Manifest;
use App\Connectors\Runtime\ChannelContext;
use App\Connectors\Runtime\ChannelProfile;
use App\Connectors\Runtime\ConnectorException;

/**
 * One platform. Every connector implements this; publishing, inbox and
 * metrics are separate, optional contracts (Publisher, ...).
 *
 * A connector is stateless and does no database work: it turns a
 * ChannelContext or a ConnectAttempt into HTTP calls and typed results, and
 * reports every failure as a ConnectorException.
 */
interface Connector
{
    /**
     * What the platform can do. Static, no IO.
     */
    public function manifest(): Manifest;

    /**
     * How a channel is connected and how its credentials are kept alive.
     */
    public function auth(): AuthFlow;

    /**
     * Fetch the live profile of the channel. Doubles as the health check:
     * it succeeds only when the channel's credentials still work.
     *
     * @throws ConnectorException AuthExpired when the user must reconnect.
     */
    public function health(ChannelContext $ctx): ChannelProfile;
}
