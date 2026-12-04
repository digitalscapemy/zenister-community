<?php

namespace App\Flows\Contracts;

use App\Flows\Steps\StepFailed;

/**
 * What Flows asks of the Inbox: read one message, answer a comment, send a
 * direct message. The Inbox binds its implementation in the container;
 * until it does, App\Flows\Inbox\MissingInbox is bound, `available()` is
 * false, and flows that need the Inbox are listed as "needs Inbox" and
 * cannot be switched on.
 *
 * Both sending methods must mark what they send as sent by a flow, so the
 * message does not set a flow off again when the platform echoes it back.
 */
interface InboxGateway
{
    /**
     * Whether the Inbox is there to take these calls.
     */
    public function available(): bool;

    /**
     * The message behind `App\Events\Inbox\MessageReceived`, or null when
     * it is gone or not in that workspace.
     */
    public function message(int $teamId, string $threadId, string $messageId): ?IncomingMessage;

    /**
     * Reply to a comment, in public, under the comment.
     *
     * @return string The ID of the inbox message that was sent.
     *
     * @throws StepFailed with a sentence a member can read when the platform refuses.
     */
    public function replyToComment(int $teamId, string $threadId, string $messageId, string $text, string $flowId): string;

    /**
     * Send a direct message to the author of a message: in the same
     * conversation for a direct message, as a private reply for a comment
     * (only where the platform allows it).
     *
     * @return string The ID of the inbox message that was sent.
     *
     * @throws StepFailed with a sentence a member can read when the platform refuses.
     */
    public function sendDirectMessage(int $teamId, string $threadId, string $messageId, string $text, string $flowId): string;
}
