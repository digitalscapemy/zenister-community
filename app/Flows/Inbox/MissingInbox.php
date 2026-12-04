<?php

namespace App\Flows\Inbox;

use App\Flows\Contracts\InboxGateway;
use App\Flows\Contracts\IncomingMessage;
use App\Flows\Steps\StepFailed;

/**
 * Stands in until the Inbox binds its own InboxGateway: nothing can be
 * read or sent, and everything that needs the Inbox says so.
 */
final class MissingInbox implements InboxGateway
{
    public function available(): bool
    {
        return false;
    }

    public function message(int $teamId, string $threadId, string $messageId): ?IncomingMessage
    {
        return null;
    }

    public function replyToComment(int $teamId, string $threadId, string $messageId, string $text, string $flowId): string
    {
        throw new StepFailed('needs_inbox', 'Replying to comments needs the Inbox, which is not available yet.');
    }

    public function sendDirectMessage(int $teamId, string $threadId, string $messageId, string $text, string $flowId): string
    {
        throw new StepFailed('needs_inbox', 'Sending direct messages needs the Inbox, which is not available yet.');
    }
}
