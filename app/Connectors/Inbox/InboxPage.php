<?php

namespace App\Connectors\Inbox;

/**
 * What one pull returned.
 */
final readonly class InboxPage
{
    /**
     * @param  list<InboxItem>  $items
     * @param  array<string, mixed>  $cursor  Kept for the next pull of the same kind.
     * @param  bool  $more  There is more to read right away with the returned cursor.
     */
    public function __construct(
        public array $items = [],
        public array $cursor = [],
        public bool $more = false,
    ) {}
}
