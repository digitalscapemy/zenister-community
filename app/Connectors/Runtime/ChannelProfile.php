<?php

namespace App\Connectors\Runtime;

/**
 * How an account looks on its platform right now. Fetching it is also the
 * health check: it only succeeds when the channel's credentials work.
 */
final readonly class ChannelProfile
{
    /**
     * @param  array<string, mixed>  $metadata  Not secret; merged into `channels.metadata`.
     */
    public function __construct(
        public string $externalId,
        public string $name,
        public ?string $handle = null,
        public ?string $avatarUrl = null,
        public ?string $profileUrl = null,
        public array $metadata = [],
    ) {}
}
