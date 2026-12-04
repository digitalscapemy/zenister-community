<?php

namespace App\Inbox;

use App\Connectors\Inbox\InboxKind;
use App\Connectors\Inbox\InboxManifest;
use App\Connectors\Inbox\InboxTarget;
use App\Enums\ChannelStatus;
use App\Models\InboxMessage;
use App\Models\InboxThread;

/**
 * What can be done to a conversation and to each of its messages on the
 * platform, from the connector's manifest and the channel's state. The
 * Inbox screen only shows what is listed here, and the actions check the
 * same lists again.
 */
class ThreadActions
{
    /** Platforms that keep one owner answer per conversation: only that answer can be deleted. */
    private const DELETE_OWN_ONLY = [InboxKind::Review];

    public function __construct(private InboxSources $sources) {}

    /**
     * Actions the platform allows for the thread's kind: reply, like, hide, delete.
     *
     * @return list<string>
     */
    public function forThread(InboxThread $thread): array
    {
        if ($this->sources->source($thread->platform) === null) {
            return [];
        }

        return $this->sources->manifest($thread->platform)?->actions($thread->kind) ?? [];
    }

    /**
     * Why a reply cannot be sent right now, or null when it can.
     */
    public function replyBlocker(InboxThread $thread): ?InboxProblem
    {
        $channel = $thread->channel;

        if ($this->sources->source($thread->platform) === null) {
            return InboxProblem::disabled();
        }

        if (! in_array(InboxManifest::REPLY, $this->forThread($thread), true)) {
            return InboxProblem::notSupported('Replying');
        }

        if ($channel->disconnected_at !== null || $channel->status === ChannelStatus::ReconnectRequired || $channel->status === ChannelStatus::Disconnected
            || $this->sources->missingScopes($channel, $thread->kind) !== []) {
            return InboxProblem::reconnect($channel->name);
        }

        if (! $thread->replyWindowOpen()) {
            return InboxProblem::windowClosed(InboxPresenter::platformName($thread->platform));
        }

        return null;
    }

    /**
     * Actions for one message: like and hide for what others wrote, delete
     * where the platform lets the channel remove it.
     *
     * @param  list<string>|null  $threadActions  `forThread()`, when already known.
     * @return list<string>
     */
    public function forMessage(InboxThread $thread, InboxMessage $message, ?array $threadActions = null): array
    {
        if ($message->external_id === null || $message->removed_at !== null) {
            return [];
        }

        $allowed = $threadActions ?? $this->forThread($thread);
        $actions = [];

        if (! $message->from_self && in_array(InboxManifest::LIKE, $allowed, true)) {
            $actions[] = InboxManifest::LIKE;
        }

        if (! $message->from_self && in_array(InboxManifest::HIDE, $allowed, true)) {
            $actions[] = InboxManifest::HIDE;
        }

        if (in_array(InboxManifest::DELETE, $allowed, true) && ($message->from_self || ! in_array($thread->kind, self::DELETE_OWN_ONLY, true))) {
            $actions[] = InboxManifest::DELETE;
        }

        return $actions;
    }

    /**
     * What a connector needs to answer in a conversation or act on one message.
     */
    public function target(InboxThread $thread, ?InboxMessage $message): InboxTarget
    {
        return new InboxTarget(
            kind: $thread->kind,
            threadExternalId: $thread->external_thread_id,
            messageExternalId: $message?->external_id,
            participantId: $thread->participant_external_id,
            participantHandle: is_string($thread->participant['handle'] ?? null) ? $thread->participant['handle'] : null,
            postExternalId: $thread->external_post_id,
            threadMeta: $thread->platform_meta ?? [],
            messageMeta: $message === null ? [] : ($message->platform_meta ?? []),
            messageFromSelf: $message !== null && $message->from_self,
        );
    }
}
