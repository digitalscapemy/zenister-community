<?php

namespace App\Events\Inbox;

use Illuminate\Foundation\Events\Dispatchable;

/**
 * Someone wrote to a channel: a new comment, direct message, review or
 * mention was stored. Fired once per message, after it is committed, and
 * never for the channel's own messages.
 *
 * Carries IDs only, so it is safe to queue. For Flows ("incoming message
 * matches a keyword") and, later, the `message.received` webhook.
 */
final class MessageReceived
{
    use Dispatchable;

    /**
     * @param  string  $kind  comment | dm | review | mention
     * @param  bool  $newThread  The message started its conversation.
     */
    public function __construct(
        public int $teamId,
        public string $threadId,
        public string $messageId,
        public string $channelId,
        public string $kind,
        public bool $newThread = false,
    ) {}
}
