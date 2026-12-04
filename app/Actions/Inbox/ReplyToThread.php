<?php

namespace App\Actions\Inbox;

use App\Inbox\InboxProblem;
use App\Inbox\InboxSources;
use App\Inbox\ThreadActions;
use App\Inbox\ThreadStatus;
use App\Jobs\Inbox\SendInboxReplyJob;
use App\Models\InboxMessage;
use App\Models\InboxThread;
use App\Models\SavedReply;
use App\Models\User;
use App\Webhooks\WebhookEvents;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Answer a conversation on its platform. The reply is stored first, as
 * "sending", and a job sends it: the request never waits for a platform.
 * See docs/ARCHITECTURE.md section 7.1.
 *
 * The caller has checked that the member may reply (inbox:reply) and that
 * the thread belongs to the workspace.
 */
class ReplyToThread
{
    public function __construct(
        private ThreadActions $actions,
        private InboxSources $sources,
    ) {}

    /**
     * @param  string  $via  web | api | mcp | flow
     * @param  InboxMessage|null  $answering  The message being answered; the newest inbound one when not given.
     * @param  array<string, mixed>  $meta  Kept with the reply (the flow that sent it).
     *
     * @throws InboxProblem
     */
    public function handle(
        InboxThread $thread,
        string $text,
        ?User $by = null,
        bool $markDone = false,
        ?SavedReply $savedReply = null,
        string $via = 'web',
        ?InboxMessage $answering = null,
        array $meta = [],
    ): InboxMessage {
        $text = trim($text);
        $blocker = $this->actions->replyBlocker($thread);

        if ($blocker !== null) {
            throw $blocker;
        }

        if ($text === '') {
            throw new InboxProblem('validation_failed', 'Write a reply first.');
        }

        $max = $this->sources->manifest($thread->platform)?->replyMax($thread->kind);

        if ($max !== null && mb_strlen($text) > $max) {
            throw new InboxProblem('validation_failed', "This reply is too long for the platform: {$max} characters at most.");
        }

        // What is answered: the newest thing the other side wrote.
        $answered = $answering ?? InboxMessage::query()
            ->where('thread_id', $thread->id)
            ->where('direction', InboxMessage::IN)
            ->whereNull('removed_at')
            ->whereNotNull('external_id')
            ->latest('sent_at')
            ->first();

        $was = $thread->status;

        $message = DB::transaction(function () use ($thread, $text, $by, $markDone, $savedReply, $via, $answered, $meta) {
            $message = InboxMessage::query()->create([
                'team_id' => $thread->team_id,
                'channel_id' => $thread->channel_id,
                'thread_id' => $thread->id,
                'parent_external_id' => $answered?->external_id,
                'direction' => InboxMessage::OUT,
                'from_self' => true,
                'body' => $text,
                'delivery_status' => InboxMessage::PENDING,
                'sent_by' => $by?->id,
                'sent_via' => $via,
                'platform_meta' => $meta === [] ? null : $meta,
                'sent_at' => now(),
            ]);

            $thread->forceFill([
                'message_count' => $thread->message_count + 1,
                'last_message_at' => $message->sent_at,
                'last_message_preview' => IngestInboxItems::preview($text),
                // An automatic reply does not read the conversation for the team.
                'unread_count' => $via === 'flow' ? $thread->unread_count : 0,
                'status' => $markDone ? ThreadStatus::Done : $thread->status,
                // Answered by a person: it is not waiting for its snooze any more.
                'snoozed_until' => $via === 'flow' && ! $markDone ? $thread->snoozed_until : null,
                'snoozed_by' => $via === 'flow' && ! $markDone ? $thread->snoozed_by : null,
            ])->save();

            $savedReply?->increment('usage_count');

            return $message;
        });

        SendInboxReplyJob::dispatch($message->id);

        if ($was !== $thread->status) {
            app(WebhookEvents::class)->threadUpdated($thread, ['status' => ['from' => $was->value, 'to' => $thread->status->value]]);
        }

        return $message;
    }

    /**
     * The message of this conversation an agent or the API asked to answer:
     * one the other side wrote, still there and known to the platform.
     *
     * @throws InboxProblem
     */
    public function answerable(InboxThread $thread, string $messageId): InboxMessage
    {
        $message = Str::isUuid($messageId) ? InboxMessage::query()
            ->where('thread_id', $thread->id)
            ->where('direction', InboxMessage::IN)
            ->find(strtolower($messageId)) : null;

        if ($message === null) {
            throw new InboxProblem('validation_failed', 'No message from the other side with that ID is in this conversation.');
        }

        if ($message->removed_at !== null || $message->external_id === null) {
            throw new InboxProblem('validation_failed', 'That message was removed on the platform and cannot be answered.');
        }

        return $message;
    }
}
