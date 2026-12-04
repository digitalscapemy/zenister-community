<?php

namespace App\Actions\Inbox;

use App\Connectors\Inbox\InboxAuthor;
use App\Connectors\Inbox\InboxItem;
use App\Connectors\Inbox\InboxKind;
use App\Connectors\Inbox\InboxManifest;
use App\Events\Inbox\MessageReceived;
use App\Inbox\InboxSources;
use App\Inbox\ThreadStatus;
use App\Models\Channel;
use App\Models\InboxMessage;
use App\Models\InboxThread;
use App\Models\PostTarget;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;

/**
 * Store what a platform reported, once. Polling and webhooks both end here,
 * and may report the same message any number of times: the platform's
 * message ID decides (`inbox_messages` is unique on channel + external ID).
 *
 * A new inbound message opens its conversation again and counts as unread;
 * a message of the channel's own account, written anywhere, means the
 * conversation was answered.
 *
 * A new inbound message also ends a snooze: the conversation is back in
 * the Open list at once.
 *
 * Outbound webhooks: `thread.created` and `message.received` are sent by
 * App\Listeners\SendInboxWebhooks, from the MessageReceived event
 * dispatched below.
 */
class IngestInboxItems
{
    /** @var array<string, InboxThread> Conversations looked at during one call. */
    private array $threads = [];

    public function __construct(private InboxSources $sources) {}

    /**
     * @param  list<InboxItem>  $items
     * @return int How many new inbound messages were stored.
     */
    public function handle(Channel $channel, array $items): int
    {
        $manifest = $this->sources->manifest($channel->platform);

        if ($manifest === null || $items === []) {
            return 0;
        }

        // Oldest first: a top level comment before its replies, a review before its answer.
        usort($items, fn (InboxItem $a, InboxItem $b) => [$a->removed, $a->sentAt->getTimestamp()] <=> [$b->removed, $b->sentAt->getTimestamp()]);

        $events = [];
        $this->threads = [];

        // Most of a pull is known already: one query finds those, and they need no transaction.
        $known = InboxMessage::query()
            ->where('channel_id', $channel->id)
            ->whereIn('external_id', array_values(array_unique(array_map(fn (InboxItem $item) => $item->externalId, $items))))
            ->get()
            ->keyBy('external_id');

        foreach ($items as $item) {
            if ($item->externalId === '' || ! $manifest->has($item->kind)) {
                continue;
            }

            $existing = $known->get($item->externalId);

            if ($existing !== null) {
                $this->seenAgain($existing, $item);

                continue;
            }

            $event = null;

            // Twice: when another worker stored the same message or opened the same conversation a moment ago, the second look finds it.
            for ($try = 0; $try < 2; $try++) {
                try {
                    $event = DB::transaction(fn () => $this->store($channel, $item, $manifest));

                    break;
                } catch (UniqueConstraintViolationException) {
                    continue;
                }
            }

            if ($event !== null) {
                $events[] = $event;
            }
        }

        $this->threads = [];

        foreach ($events as $event) {
            MessageReceived::dispatch(...$event);
        }

        return count($events);
    }

    /**
     * @return array{0: int, 1: string, 2: string, 3: string, 4: string, 5: bool}|null The arguments of MessageReceived for a new inbound message.
     */
    private function store(Channel $channel, InboxItem $item, InboxManifest $manifest): ?array
    {
        $existing = InboxMessage::query()
            ->where('channel_id', $channel->id)
            ->where('external_id', $item->externalId)
            ->first();

        if ($existing !== null) {
            $this->seenAgain($existing, $item);

            return null;
        }

        if ($item->removed) {
            return null;
        }

        $thread = $this->thread($channel, $item);

        if ($thread === null) {
            // The channel's own post or comment, with nobody to talk to.
            if ($item->fromSelf && ($item->participant === null || $item->kind !== InboxKind::DirectMessage)) {
                return null;
            }

            $thread = $this->open($channel, $item);
            $created = true;
        } else {
            $created = false;
        }

        // A reply sent from Zenister whose webhook echo came back before the platform's answer was saved.
        if ($item->fromSelf && $this->adopt($thread, $item)) {
            return null;
        }

        $message = InboxMessage::query()->create([
            'team_id' => $channel->team_id,
            'channel_id' => $channel->id,
            'thread_id' => $thread->id,
            'external_id' => $item->externalId,
            'parent_external_id' => $item->parentExternalId,
            'direction' => $item->fromSelf ? InboxMessage::OUT : InboxMessage::IN,
            'from_self' => $item->fromSelf,
            'author' => $item->author?->toArray(),
            'body' => $item->body,
            'attachments' => $item->attachments === [] ? null : $item->attachments,
            'hidden' => $item->hidden ?? false,
            'liked' => $item->liked ?? false,
            'delivery_status' => $item->fromSelf ? InboxMessage::SENT : null,
            'external_url' => $item->url,
            'platform_meta' => $item->meta === [] ? null : $item->meta,
            'sent_at' => $item->sentAt,
        ]);

        $this->touch($thread, $item, $manifest, $channel);

        return $item->fromSelf ? null : [$channel->team_id, $thread->id, $message->id, $channel->id, $item->kind->value, $created];
    }

    /**
     * The conversation the item belongs to, locked, or null when there is none yet.
     */
    private function thread(Channel $channel, InboxItem $item): ?InboxThread
    {
        if ($item->threadExternalId !== null && $item->threadExternalId !== '') {
            return InboxThread::query()
                ->where('channel_id', $channel->id)
                ->where('kind', $item->kind->value)
                ->where('external_thread_id', $item->threadExternalId)
                ->lockForUpdate()
                ->first();
        }

        // No conversation named: it joins the one its parent is in.
        $parentThread = $item->parentExternalId === null ? null : InboxMessage::query()
            ->where('channel_id', $channel->id)
            ->where('external_id', $item->parentExternalId)
            ->value('thread_id');

        if (is_string($parentThread)) {
            return InboxThread::query()->whereKey($parentThread)->lockForUpdate()->first();
        }

        return InboxThread::query()
            ->where('channel_id', $channel->id)
            ->where('kind', $item->kind->value)
            ->where('external_thread_id', $item->externalId)
            ->lockForUpdate()
            ->first();
    }

    private function open(Channel $channel, InboxItem $item): InboxThread
    {
        $person = $item->participant ?? $item->author;

        return InboxThread::query()->create([
            'team_id' => $channel->team_id,
            'channel_id' => $channel->id,
            'platform' => $channel->platform,
            'kind' => $item->kind,
            'external_thread_id' => $item->threadExternalId ?? $item->externalId,
            'post_target_id' => $this->postTarget($channel, $item->postExternalId),
            'external_post_id' => $item->postExternalId,
            'external_post_url' => $item->postUrl,
            'post_excerpt' => $item->postExcerpt,
            'participant' => $person?->toArray(),
            'participant_external_id' => $person?->id,
            'participant_search' => self::searchable($person),
            'status' => ThreadStatus::Open,
            'rating' => $item->rating,
            'last_message_at' => $item->sentAt,
            'external_url' => $item->url,
            'platform_meta' => $item->threadMeta === [] ? null : $item->threadMeta,
        ]);
    }

    /**
     * A message that was stored before, reported again: keep what can
     * change on the platform (removed, the text of an edited review,
     * hidden, liked) and learn a name the first report did not have.
     */
    private function seenAgain(InboxMessage $message, InboxItem $item): void
    {
        if ($item->removed) {
            if ($message->removed_at === null) {
                $message->forceFill(['removed_at' => now()])->save();
            }

            return;
        }

        $changes = [];

        if ($item->body !== '' && $item->body !== $message->body && $message->delivery_status !== InboxMessage::PENDING) {
            $changes['body'] = $item->body;
        }

        if ($item->hidden !== null && $item->hidden !== $message->hidden) {
            $changes['hidden'] = $item->hidden;
        }

        if ($item->liked !== null && $item->liked !== $message->liked) {
            $changes['liked'] = $item->liked;
        }

        if ($item->author?->name !== null && ($message->author['name'] ?? null) === null && ! $message->from_self) {
            $changes['author'] = $item->author->toArray();
        }

        if ($changes !== []) {
            $message->forceFill($changes)->save();
        }

        $person = $item->participant ?? ($item->fromSelf ? null : $item->author);

        if ($person?->name === null && $item->rating === null && ! isset($changes['body'])) {
            return;
        }

        $thread = $this->threads[$message->thread_id] ??= $message->thread;
        $update = [];

        if ($person?->name !== null && ($thread->participant['name'] ?? null) === null && ($thread->participant_external_id === null || $thread->participant_external_id === $person->id)) {
            $update['participant'] = $person->toArray();
            $update['participant_search'] = self::searchable($person);
        }

        if ($item->rating !== null && $item->rating !== $thread->rating && ! $item->fromSelf) {
            $update['rating'] = $item->rating;
        }

        if (isset($changes['body']) && $thread->last_message_at->equalTo($message->sent_at)) {
            $update['last_message_preview'] = self::preview($item->body);
        }

        if ($update !== []) {
            $thread->forceFill($update)->save();
        }
    }

    /**
     * Give a reply that is still waiting for its platform ID the ID of the
     * echo, instead of storing the echo as a second message.
     */
    private function adopt(InboxThread $thread, InboxItem $item): bool
    {
        $pending = InboxMessage::query()
            ->where('thread_id', $thread->id)
            ->where('direction', InboxMessage::OUT)
            ->whereNull('external_id')
            ->whereIn('delivery_status', [InboxMessage::PENDING, InboxMessage::SENT])
            ->where('body', $item->body)
            ->where('created_at', '>=', now()->subMinutes(15))
            ->oldest('created_at')
            ->lockForUpdate()
            ->first();

        if ($pending === null) {
            return false;
        }

        $pending->forceFill([
            'external_id' => $item->externalId,
            'external_url' => $pending->external_url ?? $item->url,
            'platform_meta' => [...($pending->platform_meta ?? []), ...$item->meta] ?: null,
        ])->save();

        return true;
    }

    /**
     * Count the new message on its conversation.
     */
    private function touch(InboxThread $thread, InboxItem $item, InboxManifest $manifest, Channel $channel): void
    {
        $update = ['message_count' => $thread->message_count + 1];
        $newest = $thread->message_count === 0 || $item->sentAt->greaterThanOrEqualTo($thread->last_message_at);

        if ($newest) {
            $update['last_message_at'] = $item->sentAt;
            $update['last_message_preview'] = self::preview($item->body, $item->attachments !== []);
        }

        if ($item->fromSelf) {
            // Answered, here or on the platform itself.
            if ($thread->last_inbound_at === null || $item->sentAt->greaterThanOrEqualTo($thread->last_inbound_at)) {
                $update['unread_count'] = 0;
            }
        } else {
            $update['unread_count'] = $thread->unread_count + 1;
            $update['status'] = ThreadStatus::Open;
            // The person wrote again: a snoozed conversation is back at once.
            $update['snoozed_until'] = null;
            $update['snoozed_by'] = null;

            if ($thread->last_inbound_at === null || $item->sentAt->greaterThan($thread->last_inbound_at)) {
                $update['last_inbound_at'] = $item->sentAt;

                $window = $manifest->replyWindow($item->kind);
                $update['reply_window_ends_at'] = $window === null ? null : $item->sentAt->addSeconds($window);
            }

            if ($item->rating !== null) {
                $update['rating'] = $item->rating;
            }
        }

        $person = $item->participant ?? ($item->fromSelf ? null : $item->author);

        if ($person?->name !== null && ($thread->participant['name'] ?? null) === null) {
            $update['participant'] = $person->toArray();
            $update['participant_external_id'] = $thread->participant_external_id ?? $person->id;
            $update['participant_search'] = self::searchable($person);
        }

        if ($thread->external_post_id === null && $item->postExternalId !== null) {
            $update['external_post_id'] = $item->postExternalId;
            $update['post_target_id'] = $this->postTarget($channel, $item->postExternalId);
        }

        if ($thread->external_post_url === null && $item->postUrl !== null) {
            $update['external_post_url'] = $item->postUrl;
        }

        if ($thread->post_excerpt === null && $item->postExcerpt !== null && $item->postExcerpt !== '') {
            $update['post_excerpt'] = $item->postExcerpt;
        }

        if ($item->threadMeta !== []) {
            $update['platform_meta'] = [...($thread->platform_meta ?? []), ...$item->threadMeta];
        }

        $thread->forceFill($update)->save();
    }

    /**
     * The post published from Zenister that the comment is on, if it is one.
     */
    private function postTarget(Channel $channel, ?string $externalPostId): ?string
    {
        if ($externalPostId === null || $externalPostId === '') {
            return null;
        }

        $id = PostTarget::query()
            ->where('channel_id', $channel->id)
            ->where('external_id', $externalPostId)
            ->value('id');

        return is_string($id) ? $id : null;
    }

    private static function searchable(?InboxAuthor $person): ?string
    {
        $text = trim(mb_strtolower(($person->name ?? '').' '.($person->handle ?? '')));

        return $text === '' ? null : mb_substr($text, 0, 250);
    }

    public static function preview(string $body, bool $hasAttachment = false): ?string
    {
        $text = trim((string) preg_replace('/\s+/u', ' ', $body));

        if ($text === '') {
            return $hasAttachment ? 'Sent an attachment' : null;
        }

        return mb_strimwidth($text, 0, 180, '…');
    }
}
