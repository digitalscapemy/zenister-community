<?php

namespace App\Connectors\Runtime;

use App\Models\Channel;

/**
 * Everything a connector needs to act for one channel: the channel, its
 * decrypted tokens and the developer app that issued them.
 *
 * Built by ChannelContexts, which also makes sure the token is fresh. A
 * connector never reads the database, refreshes a token or sleeps.
 */
final readonly class ChannelContext
{
    public function __construct(
        public Channel $channel,
        public TokenSet $tokens,
        public AppCredentials $app,
    ) {}

    /**
     * A value from the channel's metadata (instance host, API root, ...).
     */
    public function meta(string $key, mixed $default = null): mixed
    {
        return $this->channel->metadata[$key] ?? $default;
    }
}
