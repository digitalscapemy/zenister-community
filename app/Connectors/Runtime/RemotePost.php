<?php

namespace App\Connectors\Runtime;

use Carbon\CarbonImmutable;

/**
 * A post as a platform lists it on the account: the account's own history,
 * not only what went out through Zenister. No numbers: those come from
 * `MetricsSource::postMetrics()`.
 */
final readonly class RemotePost
{
    /**
     * @param  string  $kind  post | quote | repost | reply (App\Models\ChannelPost::KINDS)
     */
    public function __construct(
        public string $externalId,
        public CarbonImmutable $publishedAt,
        public string $kind = 'post',
        public ?string $text = null,
        public ?string $permalink = null,
        public ?string $mediaType = null,
    ) {}
}
