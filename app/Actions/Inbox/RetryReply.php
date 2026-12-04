<?php

namespace App\Actions\Inbox;

use App\Inbox\InboxProblem;
use App\Inbox\ThreadActions;
use App\Jobs\Inbox\SendInboxReplyJob;
use App\Models\InboxMessage;

/**
 * Send a failed reply again, because a person asked for it.
 */
class RetryReply
{
    public function __construct(private ThreadActions $actions) {}

    /**
     * @throws InboxProblem
     */
    public function handle(InboxMessage $message): InboxMessage
    {
        if ($message->direction !== InboxMessage::OUT || $message->delivery_status !== InboxMessage::FAILED) {
            throw new InboxProblem('not_failed', 'Only a reply that failed can be sent again.', 409);
        }

        $blocker = $this->actions->replyBlocker($message->thread);

        if ($blocker !== null) {
            throw $blocker;
        }

        $message->forceFill([
            'delivery_status' => InboxMessage::PENDING,
            'error_class' => null,
            'error_code' => null,
            'error_message' => null,
            // The timeout for lost jobs counts from here.
            'created_at' => now(),
        ])->save();

        SendInboxReplyJob::dispatch($message->id);

        return $message;
    }
}
