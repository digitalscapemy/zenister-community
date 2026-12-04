<?php

namespace App\Jobs\Inbox;

use App\Actions\Inbox\DeliverReply;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * Send one reply written in the inbox. Never retried by the queue: a second
 * send could post the same answer twice. A reply whose job is lost is marked
 * failed by `inbox:sync` after a while.
 */
class SendInboxReplyJob implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public int $timeout = 60;

    public function __construct(public string $messageId) {}

    public function handle(DeliverReply $deliver): void
    {
        $deliver->handle($this->messageId);
    }
}
