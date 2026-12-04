<?php

namespace App\Connectors\Runtime;

/**
 * One post for one channel (a "target"), as handed to a Publisher.
 */
final readonly class PublishRequest
{
    /**
     * @param  string  $idempotencyKey  Stable per target (its ID). Never random: a retry must reuse it.
     * @param  string  $postType  A key of the manifest's `postTypes` (feed, reel, story, article, ...).
     * @param  list<PublishMedia>  $media
     * @param  array<string, mixed>  $options  Platform options, validated against the manifest's option schema.
     */
    public function __construct(
        public string $idempotencyKey,
        public string $text = '',
        public array $media = [],
        public array $options = [],
        public string $postType = 'feed',
    ) {}
}
