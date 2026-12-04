<?php

namespace App\Connectors\Inbox;

/**
 * A reply the platform accepted.
 */
final readonly class InboxSent
{
    /**
     * @param  string|null  $externalId  The platform's ID of the new message, when it gives one.
     * @param  array<string, mixed>  $meta
     * @param  bool  $replaces  The platform keeps one answer per conversation (a review): this one took the place of the earlier one.
     */
    public function __construct(
        public ?string $externalId = null,
        public ?string $url = null,
        public array $meta = [],
        public bool $replaces = false,
    ) {}
}
