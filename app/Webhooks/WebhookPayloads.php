<?php

namespace App\Webhooks;

use App\Enums\ChannelStatus;
use App\Enums\MediaStatus;
use App\Enums\PublishErrorClass;
use App\Inbox\InboxPresenter;
use App\Media\MediaFailure;
use App\Models\Channel;
use App\Models\InboxMessage;
use App\Models\InboxThread;
use App\Models\Media;
use App\Models\Post;
use App\Models\PostTarget;
use App\Models\Team;
use App\Posts\PostPresenter;
use Carbon\CarbonImmutable;
use DateTimeInterface;

/**
 * The objects inside an event's `data`: docs/API.md section 5.3.
 *
 * The field names are the ones PostPresenter uses for the app's own JSON,
 * without the parts that only make sense for a signed-in member (`can`,
 * labels, the files of the media library). When the public REST API has its
 * own resource classes, these methods should hand over to them, so that a
 * webhook and a REST response never drift apart.
 */
final class WebhookPayloads
{
    /**
     * @return array<string, mixed>
     */
    public static function post(Post $post): array
    {
        $post->loadMissing('targets.channel');

        return [
            'id' => $post->id,
            'status' => $post->status->value,
            'text' => $post->body,
            'scheduled_at' => self::time($post->scheduled_at),
            'published_at' => self::time($post->published_at),
            'timezone' => $post->timezone,
            'origin' => $post->origin,
            'metadata' => (object) ($post->metadata ?? []),
            'targets' => $post->targets->map(fn (PostTarget $target) => self::target($target))->values()->all(),
            'created_at' => self::time($post->created_at),
            'updated_at' => self::time($post->updated_at),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public static function target(PostTarget $target): array
    {
        return [
            'id' => $target->id,
            'post_id' => $target->post_id,
            'channel_id' => $target->channel_id,
            'platform' => $target->platform,
            'post_type' => $target->post_type,
            // `queued` shows as scheduled and `processing` as publishing.
            'status' => $target->status->publicValue(),
            'attempts' => $target->attempts,
            'scheduled_at' => self::time($target->scheduled_at),
            'published_at' => self::time($target->published_at),
            'platform_post_id' => $target->external_id,
            'permalink' => $target->external_url,
            'error' => self::error($target),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public static function channel(Channel $channel): array
    {
        return [
            ...PostPresenter::channel($channel),
            // Channel sets are not built yet; the key is here so its arrival changes nothing.
            'sets' => [],
        ];
    }

    /**
     * A conversation of the inbox. IDs are the app's own (UUIDs, and the
     * user ID for a member), like everywhere else in a payload.
     *
     * @return array<string, mixed>
     */
    public static function thread(InboxThread $thread): array
    {
        $string = fn (string $key) => is_string($thread->participant[$key] ?? null) && $thread->participant[$key] !== '' ? $thread->participant[$key] : null;

        return [
            'id' => $thread->id,
            'channel_id' => $thread->channel_id,
            'platform' => $thread->platform,
            'kind' => $thread->kind->value,
            'status' => $thread->status->value,
            'snoozed_until' => $thread->isSnoozed() ? self::time($thread->snoozed_until) : null,
            'assignee_member_id' => $thread->assignee_id,
            'participant' => ['name' => $string('name'), 'handle' => $string('handle')],
            'rating' => $thread->rating,
            'last_message_preview' => $thread->last_message_preview,
            'last_message_at' => self::time($thread->last_message_at),
        ];
    }

    /**
     * One message of a conversation: what a person wrote (`inbound`), or
     * the workspace's answer (`outbound`).
     *
     * @return array<string, mixed>
     */
    public static function message(InboxMessage $message): array
    {
        $outbound = $message->direction === InboxMessage::OUT;
        $removed = $message->removed_at !== null;

        return [
            'id' => $message->id,
            'thread_id' => $message->thread_id,
            'kind' => $outbound ? 'outbound' : 'inbound',
            'text' => $removed ? '' : $message->body,
            'attachments' => $removed ? [] : InboxPresenter::attachments($message->attachments),
            'author' => match (true) {
                ! $outbound => ['type' => 'participant', 'name' => is_string($message->author['name'] ?? null) ? $message->author['name'] : null],
                $message->sent_via === 'flow' => ['type' => 'flow', 'name' => null],
                $message->sender !== null => ['type' => 'member', 'name' => $message->sender->name],
                default => ['type' => 'channel', 'name' => null],
            },
            'status' => match (true) {
                ! $outbound => 'received',
                $message->delivery_status === InboxMessage::PENDING => 'sending',
                $message->delivery_status === InboxMessage::FAILED => 'failed',
                default => 'sent',
            },
            'error' => $message->delivery_status === InboxMessage::FAILED
                ? ['class' => $message->error_class, 'code' => $message->error_code, 'message' => $message->error_message]
                : null,
            'sent_at' => self::time($message->sent_at),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public static function media(Media $media): array
    {
        return [
            'id' => $media->id,
            'status' => $media->status->value,
            'kind' => $media->kind,
            'filename' => $media->original_name,
            'content_type' => $media->mime,
            'size_bytes' => $media->size_bytes,
            'error' => $media->status === MediaStatus::Failed ? [
                'code' => (string) $media->error_code,
                'message' => MediaFailure::message((string) $media->error_code),
            ] : null,
        ];
    }

    /**
     * Where an owner changes the plan of a workspace.
     */
    public static function billingUrl(int $teamId): ?string
    {
        $slug = Team::query()->whereKey($teamId)->value('slug');

        return is_string($slug) ? route('billing.show', ['team' => $slug]) : null;
    }

    /**
     * Where a member reconnects a channel.
     */
    public static function reconnectUrl(Channel $channel): string
    {
        return route('channels', ['workspace' => $channel->team->slug]);
    }

    /**
     * @return array<string, mixed>|null
     */
    private static function error(PostTarget $target): ?array
    {
        if ($target->error_class === null) {
            return null;
        }

        $channel = $target->channel;
        $reconnect = $target->error_class === PublishErrorClass::ReconnectRequired && $channel->status !== ChannelStatus::Active;

        return [
            'class' => $target->error_class->value,
            'code' => $target->error_code,
            'message' => $target->error_message,
            'action_url' => $reconnect ? self::reconnectUrl($channel) : null,
            'occurred_at' => $target->error_detail['occurred_at'] ?? self::time($target->updated_at),
        ];
    }

    private static function time(?DateTimeInterface $time): ?string
    {
        return $time === null ? null : CarbonImmutable::instance($time)->utc()->format('Y-m-d\TH:i:s\Z');
    }
}
