<?php

namespace App\Inbox;

use App\Actions\Inbox\ReplyToThread;
use App\Connectors\Inbox\InboxKind;
use App\Flows\Contracts\InboxGateway;
use App\Flows\Contracts\IncomingMessage;
use App\Flows\Inbox\MessageData;
use App\Flows\Steps\StepFailed;
use App\Models\InboxMessage;
use App\Models\InboxThread;

/**
 * The Inbox as Flows sees it (App\Flows\Contracts\InboxGateway): read the
 * message behind `App\Events\Inbox\MessageReceived`, and answer it.
 *
 * Bound in App\Providers\FlowsServiceProvider. Without it Flows falls back
 * to a stand-in (App\Flows\Inbox\MissingInbox).
 *
 * A reply goes the same way as one written by a person: stored as
 * "sending", sent by a job, marked `sent_via = flow` with the flow's ID.
 * It never sets a flow off again: MessageReceived is only fired for what
 * other people wrote.
 */
final class FlowsGateway implements InboxGateway
{
    public function __construct(private ReplyToThread $reply) {}

    public function available(): bool
    {
        return true;
    }

    public function message(int $teamId, string $threadId, string $messageId): ?IncomingMessage
    {
        $message = $this->find($teamId, $threadId, $messageId);

        if ($message === null) {
            return null;
        }

        $thread = $message->thread;

        return new MessageData(
            teamId: $teamId,
            threadId: $thread->id,
            messageId: $message->id,
            kind: $thread->kind->value,
            channelId: $thread->channel_id,
            text: $message->body,
            authorId: (string) ($message->author['id'] ?? $thread->participant_external_id ?? ''),
            authorName: is_string($message->author['name'] ?? null) ? $message->author['name'] : null,
            fromSelf: $message->from_self,
            sentByFlow: $message->sent_via === 'flow',
            postUrl: $thread->external_post_url,
        );
    }

    public function replyToComment(int $teamId, string $threadId, string $messageId, string $text, string $flowId): string
    {
        $message = $this->find($teamId, $threadId, $messageId)
            ?? throw new StepFailed('message_gone', 'The comment that set this flow off is gone.');

        if ($message->thread->kind !== InboxKind::Comment) {
            throw new StepFailed('not_a_comment', 'Only a comment can be replied to. Use "Send a direct message" for messages.');
        }

        return $this->send($message, $text, $flowId);
    }

    public function sendDirectMessage(int $teamId, string $threadId, string $messageId, string $text, string $flowId): string
    {
        $message = $this->find($teamId, $threadId, $messageId)
            ?? throw new StepFailed('message_gone', 'The message that set this flow off is gone.');

        // A private reply to a comment is a different call on every platform, and none is built.
        if ($message->thread->kind !== InboxKind::DirectMessage) {
            throw new StepFailed('not_supported', 'A direct message can only be sent in answer to a direct message for now, not to a comment.');
        }

        return $this->send($message, $text, $flowId);
    }

    private function send(InboxMessage $message, string $text, string $flowId): string
    {
        try {
            return $this->reply->handle($message->thread, $text, via: 'flow', answering: $message, meta: ['flow_id' => $flowId])->id;
        } catch (InboxProblem $problem) {
            throw new StepFailed($problem->problem, $problem->getMessage());
        }
    }

    private function find(int $teamId, string $threadId, string $messageId): ?InboxMessage
    {
        $thread = InboxThread::query()->where('team_id', $teamId)->with('channel')->find($threadId);

        if ($thread === null) {
            return null;
        }

        return InboxMessage::query()
            ->where('thread_id', $thread->id)
            ->whereNull('removed_at')
            ->find($messageId)
            ?->setRelation('thread', $thread);
    }
}
