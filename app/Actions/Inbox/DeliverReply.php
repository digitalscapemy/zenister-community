<?php

namespace App\Actions\Inbox;

use App\Actions\Engine\RefreshChannelToken;
use App\Connectors\Inbox\InboxSent;
use App\Connectors\Runtime\ConnectorException;
use App\Events\Inbox\ReplyFailed;
use App\Inbox\InboxSources;
use App\Inbox\ThreadActions;
use App\Models\InboxMessage;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;

/**
 * Send one stored reply to its platform and record the outcome: sent, with
 * the platform's ID, or failed, with the reason in the connector's words.
 *
 * Sending is not repeated automatically. A reply that failed is sent again
 * when a person presses Retry: a second attempt after a timeout could post
 * the same answer twice, and only a person can look at the platform first.
 *
 * Outbound webhooks: `message.failed` is sent by
 * App\Listeners\SendInboxWebhooks, from the ReplyFailed event.
 */
class DeliverReply
{
    public function __construct(
        private InboxSources $sources,
        private ThreadActions $actions,
        private RefreshChannelToken $tokens,
    ) {}

    public function handle(string $messageId): void
    {
        $message = InboxMessage::query()->with(['thread.channel'])->find($messageId);

        if ($message === null || $message->direction !== InboxMessage::OUT || $message->delivery_status !== InboxMessage::PENDING) {
            return;
        }

        $thread = $message->thread;
        $source = $this->sources->source($thread->platform);

        if ($source === null) {
            $this->fail($message, 'permanent', 'inbox_disabled', 'The inbox is switched off for this platform.');

            return;
        }

        $answered = $message->parent_external_id === null ? null : InboxMessage::query()
            ->where('channel_id', $message->channel_id)
            ->where('external_id', $message->parent_external_id)
            ->first();

        try {
            $sent = $source->inboxReply($this->tokens->freshContext($thread->channel), $this->actions->target($thread, $answered), $message->body);
        } catch (ConnectorException $e) {
            $this->fail($message, $e->kind->value, $e->reason, $e->getMessage());

            return;
        }

        try {
            DB::transaction(fn () => $this->sent($message, $sent));
        } catch (UniqueConstraintViolationException) {
            // The platform's echo (webhook or pull) stored this reply as a message of its own first: keep ours.
            DB::transaction(function () use ($message, $sent) {
                $echo = InboxMessage::query()
                    ->where('channel_id', $message->channel_id)
                    ->where('external_id', $sent->externalId)
                    ->whereKeyNot($message->id)
                    ->first();

                if ($echo !== null) {
                    $echo->delete();
                    $message->thread()->where('message_count', '>', 0)->decrement('message_count');
                }

                $this->sent($message, $sent);
            });
        }
    }

    private function sent(InboxMessage $message, InboxSent $sent): void
    {
        // One answer per conversation (a review): the earlier one is gone on the platform.
        if ($sent->replaces && $sent->externalId !== null) {
            $replaced = InboxMessage::query()
                ->where('channel_id', $message->channel_id)
                ->where('external_id', $sent->externalId)
                ->whereKeyNot($message->id)
                ->delete();

            if ($replaced > 0) {
                $message->thread()->where('message_count', '>=', $replaced)->decrement('message_count', $replaced);
            }
        }

        $message->forceFill([
            'external_id' => $sent->externalId ?? $message->external_id,
            'external_url' => $sent->url ?? $message->external_url,
            'platform_meta' => [...($message->platform_meta ?? []), ...$sent->meta] ?: null,
            'delivery_status' => InboxMessage::SENT,
            'error_class' => null,
            'error_code' => null,
            'error_message' => null,
        ])->save();
    }

    private function fail(InboxMessage $message, string $class, ?string $code, string $reason): void
    {
        $message->forceFill([
            'delivery_status' => InboxMessage::FAILED,
            'error_class' => $class,
            'error_code' => $code,
            'error_message' => $reason,
        ])->save();

        ReplyFailed::dispatch($message->team_id, $message->thread_id, $message->id);
    }
}
