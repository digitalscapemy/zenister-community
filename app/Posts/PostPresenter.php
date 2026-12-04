<?php

namespace App\Posts;

use App\Actions\Posts\RetryTarget;
use App\Enums\ChannelStatus;
use App\Enums\HoldReason;
use App\Enums\PostTargetStatus;
use App\Enums\PublishErrorClass;
use App\Models\Channel;
use App\Models\FlowRun;
use App\Models\Post;
use App\Models\PostMedia;
use App\Models\PostSeries;
use App\Models\PostTarget;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

/**
 * The JSON shape of a post for the composer and the Plan screen. One shape
 * for lists and for a single post; mirrored by `resources/js/types/posts.ts`.
 *
 * `can` tells the UI which actions are open to this member right now, so
 * the rules are not written twice.
 */
class PostPresenter
{
    public function __construct(private MediaLibrary $library, private AfterPublishOutcomes $afterPublish) {}

    /**
     * @return array<string, mixed>
     */
    public function one(Post $post, PostAccess $access): array
    {
        return $this->many(collect([$post]), $access)[0];
    }

    /**
     * @param  iterable<Post>  $posts
     * @return list<array<string, mixed>>
     */
    public function many(iterable $posts, PostAccess $access): array
    {
        $posts = Collection::make($posts)->values();

        $posts->each(fn (Post $post) => $post->loadMissing(['targets.channel', 'media', 'author']));

        self::loadSeries($posts, $access);

        // Every file of every post in one lookup, inside the workspace.
        $items = $this->library->find($access->team, self::mediaIds($posts));

        // How "after it is published" went for every target, in one go.
        $outcomes = $this->afterPublish->forPosts($access->team, $posts);

        $data = [];

        foreach ($posts as $post) {
            $data[] = $this->post($post, $access, $items, $outcomes);
        }

        return $data;
    }

    /**
     * The repeating posts these posts are occurrences of, in one lookup
     * inside the workspace.
     *
     * @param  Collection<int, Post>  $posts
     */
    private static function loadSeries(Collection $posts, PostAccess $access): void
    {
        $ids = $posts->map(fn (Post $post) => $post->getAttribute('series_id'))->filter()->unique()->values();

        $series = $ids->isEmpty()
            ? collect()
            : PostSeries::query()->where('team_id', $access->team->id)->whereIn('id', $ids->all())->get()->keyBy('id');

        $posts->each(fn (Post $post) => $post->setRelation('series', $series->get($post->getAttribute('series_id'))));
    }

    /**
     * @param  Collection<int, Post>  $posts
     * @return list<string>
     */
    private static function mediaIds(Collection $posts): array
    {
        $ids = [];

        foreach ($posts as $post) {
            foreach ($post->media as $row) {
                $ids[$row->media_id] = true;
            }
        }

        return array_keys($ids);
    }

    /**
     * @param  array<string, MediaItem>  $items
     * @param  array<string, list<FlowRun>>  $outcomes
     * @return array<string, mixed>
     */
    private function post(Post $post, PostAccess $access, array $items, array $outcomes): array
    {
        $targets = $post->targets;
        $own = $post->media->whereNull('post_target_id');

        $inFlight = $targets->contains(fn (PostTarget $target) => $target->status->isInFlight());
        $has = fn (PostTargetStatus ...$statuses) => $targets->contains(fn (PostTarget $target) => in_array($target->status, $statuses, true));
        $publish = $access->canPublish() && ! $inFlight;

        $chain = [];

        foreach ($post->chain() as $index => $part) {
            $chain[] = ['text' => $part['text'], 'media' => $this->media($own->where('part', $index + 1), $items)];
        }

        return [
            'id' => $post->id,
            'status' => $post->status->value,
            'status_label' => $post->status->label(),
            'held' => $targets->contains(fn (PostTarget $target) => $target->isHeld()),
            'text' => $post->body,
            'media' => $this->media($own->where('part', 0), $items),
            'chain' => $chain,
            'after_publish' => $post->options['after_publish'] ?? null,
            'schedule' => [
                'mode' => $post->schedule_mode,
                'at' => $post->scheduled_at?->toIso8601String(),
                'timezone' => $post->timezone,
            ],
            'scheduled_at' => $post->scheduled_at?->toIso8601String(),
            'published_at' => $post->published_at?->toIso8601String(),
            'sort_at' => $post->sort_at?->toIso8601String(),
            'author' => $post->author === null ? null : ['id' => $post->author->id, 'name' => $post->author->name],
            'origin' => $post->origin,
            'revision' => $post->revision,
            // Set when the post is an occurrence of a repeating post.
            'series' => $post->series === null ? null : [
                ...SeriesPresenter::one($post->series, $access),
                'occurrence_at' => $post->occurrence_at?->toIso8601String(),
                // Edited, moved or unscheduled by hand: changes to the series leave it alone.
                'detached' => (bool) $post->series_detached,
            ],
            'targets' => $targets->map(fn (PostTarget $target) => $this->target($target, $post, $access, $items, $outcomes[$target->id] ?? []))->values()->all(),
            'can' => [
                'update' => $access->canUpdate($post) && ! $inFlight && ($targets->isEmpty() || $targets->contains(fn (PostTarget $target) => $target->status->isEditable())),
                'schedule' => $publish && $has(PostTargetStatus::Draft),
                'reschedule' => $publish && $has(PostTargetStatus::Scheduled),
                'publish_now' => $publish && $has(PostTargetStatus::Draft, PostTargetStatus::Scheduled),
                'unschedule' => $publish && $has(PostTargetStatus::Scheduled, PostTargetStatus::Failed),
                'retry' => $access->canPublish() && $targets->contains(fn (PostTarget $target) => RetryTarget::retryable($target)),
                'duplicate' => $access->canDuplicate($post),
                'delete' => $access->canDelete($post) && ! $inFlight,
            ],
            'created_at' => $post->created_at?->toIso8601String(),
            'updated_at' => $post->updated_at?->toIso8601String(),
        ];
    }

    /**
     * @param  array<string, MediaItem>  $items
     * @param  list<FlowRun>  $outcomes
     * @return array<string, mixed>
     */
    private function target(PostTarget $target, Post $post, PostAccess $access, array $items, array $outcomes): array
    {
        $channel = $target->channel;
        $platform = Str::headline($target->platform);
        $reconnect = $target->error_class === PublishErrorClass::ReconnectRequired && $channel->status !== ChannelStatus::Active;

        return [
            'id' => $target->id,
            'post_id' => $target->post_id,
            'channel_id' => $target->channel_id,
            'channel' => self::channel($channel),
            'platform' => $target->platform,
            'post_type' => $target->post_type,
            // `queued` shows as scheduled and `processing` as publishing.
            'status' => $target->status->publicValue(),
            'status_label' => $target->status->label(),
            'held' => $target->isHeld(),
            'hold' => $target->isHeld() ? self::hold($target->hold_reason, $target, $platform) : null,
            'text' => $target->body_override,
            'media' => $target->has_media_override
                ? $this->media($post->media->where('post_target_id', $target->id)->where('part', 0), $items)
                : null,
            'options' => (object) ($target->options ?? []),
            'scheduled_at' => $target->scheduled_at?->toIso8601String(),
            'has_time_override' => $target->has_time_override,
            // The queue slot it sits in; null when it has a time of its own.
            'slot_at' => in_array($target->status, SlotAllocator::FREE_STATUSES, true) ? null : $target->slot_at?->toIso8601String(),
            'published_at' => $target->published_at?->toIso8601String(),
            'platform_post_id' => $target->external_id,
            'permalink' => $target->external_url,
            'attempts' => $target->attempts,
            // Only while it is retrying or waiting for a known time.
            'next_attempt_at' => in_array($target->status, [PostTargetStatus::Retrying, PostTargetStatus::Processing], true) || $target->isHeld()
                ? $target->due_at?->toIso8601String()
                : null,
            'error' => $target->error_class === null ? null : [
                'class' => $target->error_class->value,
                'code' => $target->error_code,
                'message' => $target->error_message,
                'platform_code' => $target->error_detail['platform_code'] ?? null,
                'platform_message' => $target->error_detail['platform_message'] ?? null,
                'occurred_at' => $target->error_detail['occurred_at'] ?? $target->updated_at?->toIso8601String(),
            ],
            // The first comment, the repost and the delete later of this channel, once it went out.
            // "Try again" on a failed one is for who may publish.
            'after_publish' => array_map(fn (FlowRun $run) => AfterPublishOutcomes::present($run, $access->canPublish()), $outcomes),
            'can' => [
                'retry' => $access->canPublish() && RetryTarget::retryable($target) && ! $reconnect && $channel->disconnected_at === null,
            ],
        ];
    }

    /**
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
            'status' => $channel->status->value,
        ];
    }

    /**
     * @return array{reason: string, message: string, since: string|null, until: string|null}
     */
    private static function hold(?HoldReason $reason, PostTarget $target, string $platform): array
    {
        $reason ??= HoldReason::ConnectorDisabled;

        return [
            'reason' => $reason->value,
            'message' => $reason->message($target->channel->name, $platform),
            'since' => $target->held_at?->toIso8601String(),
            // Null = until the channel is publishable again.
            'until' => $target->due_at?->toIso8601String(),
        ];
    }

    /**
     * @param  iterable<PostMedia>  $rows
     * @param  array<string, MediaItem>  $items
     * @return list<array{media_id: string, alt_text: string|null, position: int, file: array<string, mixed>|null}>
     */
    private function media(iterable $rows, array $items): array
    {
        $media = [];

        foreach (Collection::make($rows)->sortBy('position') as $row) {
            $media[] = [
                'media_id' => $row->media_id,
                'alt_text' => $row->alt_text,
                'position' => $row->position,
                // Null = the file is gone from the media library.
                'file' => isset($items[$row->media_id]) ? $items[$row->media_id]->toArray() : null,
            ];
        }

        return $media;
    }
}
