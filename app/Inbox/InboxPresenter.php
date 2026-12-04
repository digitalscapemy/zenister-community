<?php

namespace App\Inbox;

use App\Connectors\ConnectorCatalog;
use App\Models\Channel;
use App\Models\InboxMessage;
use App\Models\InboxNote;
use App\Models\InboxThread;
use App\Models\SavedReply;
use App\Models\User;

/**
 * The JSON of the Inbox screen (`/{workspace}/inbox/…`). The shapes are
 * mirrored in resources/js/features/inbox/types.ts. Times are ISO 8601 in
 * UTC.
 */
class InboxPresenter
{
    public function __construct(
        private ThreadActions $actions,
        private InboxSources $sources,
    ) {}

    public static function platformName(string $platform): string
    {
        return app(ConnectorCatalog::class)->get($platform)->name ?? ucfirst($platform);
    }

    /**
     * A row of the thread list. Expects `channel` and `assignee` loaded.
     *
     * @return array<string, mixed>
     */
    public function thread(InboxThread $thread): array
    {
        $channel = $thread->channel;

        return [
            'id' => $thread->id,
            'kind' => $thread->kind->value,
            'platform' => $thread->platform,
            'status' => $thread->status->value,
            // Set while the conversation is put away; it is still `open`, but not in the Open list.
            'snoozed_until' => $thread->isSnoozed() ? $thread->snoozed_until?->toIso8601String() : null,
            // Its snooze ran out and nobody has opened it since.
            'back_from_snooze' => $thread->isBackFromSnooze(),
            'unread' => $thread->unread_count > 0 || $thread->isBackFromSnooze(),
            'unread_count' => $thread->unread_count,
            'message_count' => $thread->message_count,
            'participant' => self::person($thread->participant),
            'rating' => $thread->rating,
            'last_message_preview' => $thread->last_message_preview,
            'last_message_at' => $thread->last_message_at->toIso8601String(),
            'external_url' => self::link($thread->external_url) ?? self::link($thread->external_post_url),
            'channel' => self::channel($channel),
            'assignee' => $thread->assignee === null ? null : self::member($thread->assignee),
        ];
    }

    /**
     * The open conversation: the row, plus what the conversation pane needs.
     *
     * @return array<string, mixed>
     */
    public function detail(InboxThread $thread): array
    {
        $actions = $this->actions->forThread($thread);
        $blocker = $this->actions->replyBlocker($thread);
        $manifest = $this->sources->manifest($thread->platform);

        return [
            ...$this->thread($thread),
            'subject' => $thread->external_post_id === null && $thread->external_post_url === null && $thread->post_excerpt === null ? null : [
                'post_id' => $thread->postTarget?->post_id,
                'url' => self::link($thread->external_post_url),
                'excerpt' => $thread->post_excerpt,
            ],
            'actions' => $actions,
            'can_reply' => $blocker === null,
            'reply_blocked' => $blocker === null ? null : ['code' => $blocker->problem, 'message' => $blocker->getMessage()],
            'reply_max' => $manifest?->replyMax($thread->kind),
            'reply_window_ends_at' => $thread->reply_window_ends_at?->toIso8601String(),
            'platform_name' => self::platformName($thread->platform),
        ];
    }

    /**
     * @param  list<string>|null  $threadActions
     * @return array<string, mixed>
     */
    public function message(InboxThread $thread, InboxMessage $message, ?array $threadActions = null): array
    {
        $outbound = $message->direction === InboxMessage::OUT;

        return [
            'id' => $message->id,
            'type' => $outbound ? 'outbound' : 'inbound',
            'text' => $message->removed_at === null ? $message->body : '',
            'attachments' => $message->removed_at === null ? self::attachments($message->attachments) : [],
            'author' => $outbound
                ? ['name' => $message->sender->name ?? ($message->sent_via === 'flow' ? 'Sent by a flow' : $thread->channel->name), 'handle' => null, 'avatar_url' => null, 'profile_url' => null, 'member' => $message->sender !== null]
                : [...self::person($message->author), 'member' => false],
            // received | sending | sent | failed
            'status' => match (true) {
                ! $outbound => 'received',
                $message->delivery_status === InboxMessage::PENDING => 'sending',
                $message->delivery_status === InboxMessage::FAILED => 'failed',
                default => 'sent',
            },
            'error' => $message->delivery_status === InboxMessage::FAILED
                ? ['class' => $message->error_class, 'code' => $message->error_code, 'message' => $message->error_message]
                : null,
            'action_error' => is_string($message->platform_meta['action_error'] ?? null) ? $message->platform_meta['action_error'] : null,
            'hidden' => $message->hidden,
            'liked' => $message->liked,
            'removed' => $message->removed_at !== null,
            'is_reply' => $message->parent_external_id !== null && ! $outbound,
            'external_url' => self::link($message->external_url),
            'actions' => $this->actions->forMessage($thread, $message, $threadActions),
            'sent_at' => $message->sent_at->toIso8601String(),
        ];
    }

    /**
     * An internal note, in the same stream as the messages.
     *
     * @return array<string, mixed>
     */
    public function note(InboxNote $note): array
    {
        return [
            'id' => $note->id,
            'type' => 'note',
            'text' => $note->body,
            'attachments' => [],
            'author' => ['name' => $note->author->name ?? 'A former member', 'handle' => null, 'avatar_url' => null, 'profile_url' => null, 'member' => true],
            'status' => 'sent',
            'error' => null,
            'action_error' => null,
            'hidden' => false,
            'liked' => false,
            'removed' => false,
            'is_reply' => false,
            'external_url' => null,
            'actions' => [],
            'sent_at' => $note->created_at?->toIso8601String(),
        ];
    }

    /**
     * What came in with a message, as the screen shows it: a picture, a
     * video, a sound or a file to open. Connectors store what the platform
     * calls it (`photo`, `gifv`, a MIME type); here it becomes one of four
     * kinds. Anything that is not a web address is left out.
     *
     * @param  array<int, mixed>|null  $attachments
     * @return list<array{type: string, url: string, name: string|null, preview_url: string|null}>
     */
    public static function attachments(?array $attachments): array
    {
        $shown = [];

        foreach ($attachments ?? [] as $attachment) {
            $url = is_array($attachment) && is_string($attachment['url'] ?? null) ? $attachment['url'] : '';

            if (preg_match('~^https?://~i', $url) !== 1) {
                continue;
            }

            $path = (string) parse_url($url, PHP_URL_PATH);
            $extension = strtolower(pathinfo($path, PATHINFO_EXTENSION));
            $declared = strtolower((string) ($attachment['type'] ?? ''));
            $preview = $attachment['preview_url'] ?? null;
            $name = $attachment['name'] ?? null;

            $type = match (true) {
                in_array($declared, ['image', 'photo', 'sticker', 'gif'], true), str_starts_with($declared, 'image/') => 'image',
                in_array($declared, ['video', 'gifv', 'animation', 'reel'], true), str_starts_with($declared, 'video/') => 'video',
                in_array($declared, ['audio', 'voice'], true), str_starts_with($declared, 'audio/') => 'audio',
                in_array($extension, ['jpg', 'jpeg', 'png', 'gif', 'webp', 'avif'], true) => 'image',
                in_array($extension, ['mp4', 'mov', 'webm', 'm4v'], true) => 'video',
                in_array($extension, ['mp3', 'm4a', 'ogg', 'oga', 'wav', 'aac'], true) => 'audio',
                default => 'file',
            };

            $shown[] = [
                'type' => $type,
                'url' => $url,
                'name' => is_string($name) && $name !== '' ? mb_substr($name, 0, 120) : (basename(rawurldecode($path)) !== '' ? mb_substr(basename(rawurldecode($path)), 0, 120) : null),
                'preview_url' => is_string($preview) && preg_match('~^https?://~i', $preview) === 1 ? $preview : null,
            ];
        }

        return $shown;
    }

    /**
     * @return array{id: string, title: string, body: string, usage_count: int}
     */
    public static function savedReply(SavedReply $reply): array
    {
        return ['id' => $reply->id, 'title' => $reply->title, 'body' => $reply->body, 'usage_count' => $reply->usage_count];
    }

    /**
     * A channel as the inbox shows it: who received the message, and
     * whether its inbox works.
     *
     * @return array<string, mixed>
     */
    public static function channel(Channel $channel): array
    {
        return [
            'id' => $channel->id,
            'platform' => $channel->platform,
            'name' => $channel->name,
            'handle' => $channel->handle,
            'avatar_url' => $channel->avatar_url,
        ];
    }

    /**
     * @return array{id: int, name: string}
     */
    public static function member(User $user): array
    {
        return ['id' => $user->id, 'name' => $user->name];
    }

    /**
     * @param  array<string, mixed>|null  $person
     * @return array{name: string|null, handle: string|null, avatar_url: string|null, profile_url: string|null}
     */
    private static function person(?array $person): array
    {
        $string = fn (string $key) => is_string($person[$key] ?? null) && $person[$key] !== '' ? $person[$key] : null;

        return [
            'name' => $string('name'),
            'handle' => $string('handle'),
            'avatar_url' => self::link($string('avatar_url')),
            'profile_url' => self::link($string('profile_url')),
        ];
    }

    /**
     * An address a platform (or a server a member named) gave us, when it
     * is a web address. Anything else, `javascript:` and `data:` included,
     * never reaches a link on the screen or an API client.
     */
    public static function link(mixed $url): ?string
    {
        return is_string($url) && preg_match('~^https?://[^\s<>"]+$~i', $url) === 1 ? $url : null;
    }
}
