<?php

namespace App\Events\Inbox;

use Illuminate\Foundation\Events\Dispatchable;

/**
 * A reply written in Zenister was refused by its platform.
 *
 * Carries IDs only. For the later `message.failed` webhook.
 */
final class ReplyFailed
{
    use Dispatchable;

    public function __construct(
        public int $teamId,
        public string $threadId,
        public string $messageId,
    ) {}
}
