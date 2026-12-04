<?php

namespace App\Inbox;

use RuntimeException;

/**
 * The inbox of this workspace was refreshed a moment ago
 * (App\Actions\Inbox\RefreshInbox). Shown as `429 rate_limited`.
 */
class InboxRefreshTooSoon extends RuntimeException
{
    public function __construct(public readonly int $retryAfter)
    {
        parent::__construct("The inbox was refreshed a moment ago. Try again in {$retryAfter} seconds.");
    }
}
