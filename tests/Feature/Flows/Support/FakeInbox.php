<?php

namespace Tests\Feature\Flows\Support;

use App\Flows\Contracts\InboxGateway;
use App\Flows\Contracts\IncomingMessage;
use App\Flows\Steps\StepFailed;

/**
 * A scripted Inbox: hands out the messages a test put in, and writes down
 * every reply and direct message it was asked to send.
 */
class FakeInbox implements InboxGateway
{
    /** @var array<string, IncomingMessage> */
    public array $messages = [];

    /** @var list<array{kind: string, thread: string, message: string, text: string, flow: string}> */
    public array $sent = [];

    public ?StepFailed $error = null;

    public function available(): bool
    {
        return true;
    }

    public function message(int $teamId, string $threadId, string $messageId): ?IncomingMessage
    {
        $message = $this->messages[$messageId] ?? null;

        return $message !== null && $message->teamId() === $teamId ? $message : null;
    }

    public function replyToComment(int $teamId, string $threadId, string $messageId, string $text, string $flowId): string
    {
        return $this->send('reply', $threadId, $messageId, $text, $flowId);
    }

    public function sendDirectMessage(int $teamId, string $threadId, string $messageId, string $text, string $flowId): string
    {
        return $this->send('dm', $threadId, $messageId, $text, $flowId);
    }

    private function send(string $kind, string $threadId, string $messageId, string $text, string $flowId): string
    {
        if ($this->error !== null) {
            throw $this->error;
        }

        $this->sent[] = ['kind' => $kind, 'thread' => $threadId, 'message' => $messageId, 'text' => $text, 'flow' => $flowId];

        return 'out-'.count($this->sent);
    }
}
