<?php

namespace App\Posts;

use App\Connectors\Contracts\Publisher;
use App\Connectors\Manifest\PostType;
use App\Connectors\Runtime\ChannelContexts;
use App\Connectors\Runtime\ConnectorException;
use App\Connectors\Runtime\ConnectorRegistry;
use App\Connectors\Runtime\PublishRequest;
use App\Enums\ChannelStatus;
use App\Models\Channel;
use App\Models\Post;
use App\Models\PostTarget;
use Illuminate\Support\Str;

/**
 * Checks a post against every channel it goes to (the "preflight" of
 * docs/API.md section 2.3). The same check runs for the composer's live
 * hints and, as the final word, before anything is scheduled.
 *
 * A channel's limits come from its connector's manifest, the account's own
 * limits, and a dry run of the connector's `plan()`: what the connector
 * cannot publish today fails here, never at publish time.
 */
class PostValidator
{
    public function __construct(
        private ConnectorRegistry $registry,
        private ChannelContexts $contexts,
        private TargetContentResolver $content,
    ) {}

    /**
     * @param  iterable<PostTarget>|null  $targets  Only these targets; default: every target that has not gone out.
     */
    public function validate(Post $post, ?iterable $targets = null): ValidationReport
    {
        $report = new ValidationReport;

        $post->loadMissing(['targets.channel', 'media']);

        $targets = $targets === null
            ? $post->targets->filter(fn (PostTarget $target) => ! $target->status->isPublished())
            : collect($targets);

        if ($post->targets->isEmpty()) {
            $report->add(null, null, 'targets_required', 'Pick at least one channel.', 'targets');
        }

        if (count($post->chain()) > Post::MAX_CHAIN_PARTS) {
            $report->add(null, null, 'too_many_parts', 'A thread can have at most '.(Post::MAX_CHAIN_PARTS + 1).' posts.', 'chain', limit: Post::MAX_CHAIN_PARTS + 1, actual: count($post->chain()) + 1);
        }

        foreach ($targets as $target) {
            $this->target($report, $post, $target);
        }

        return $report;
    }

    private function target(ValidationReport $report, Post $post, PostTarget $target): void
    {
        $channel = $target->channel;
        $content = $this->content->for($target, $post);
        $request = $content->toRequest();

        $publisher = $this->registry->has($target->platform) ? $this->registry->publisher($target->platform) : null;
        $manifest = $this->registry->has($target->platform) ? $this->registry->get($target->platform)->manifest() : null;
        $type = $manifest?->postType($target->post_type);
        $name = $manifest !== null ? $manifest->definition->name : Str::headline($target->platform);
        $limits = $this->limits($channel, $publisher);
        $threads = $manifest !== null && ($manifest->features['thread'] ?? false) === true;

        $add = fn (string $code, string $message, string $field, string $severity = ValidationReport::ERROR, ?int $limit = null, ?int $actual = null) => $report
            ->add($target->id, $target->channel_id, $code, $message, $field, $severity, $limit, $actual);

        $report->channel($target->id, [
            'target_id' => $target->id,
            'channel_id' => $target->channel_id,
            'platform' => $target->platform,
            'post_type' => $target->post_type,
            'publishable' => $publisher !== null && $channel->status === ChannelStatus::Active && $channel->disconnected_at === null,
            'text_length' => $type?->textLength($request->text) ?? mb_strlen($request->text),
            'limits' => $type === null ? null : [
                'text_max' => isset($limits['text_max']) ? (int) $limits['text_max'] : $type->textMax,
                'count_by' => $type->countBy,
                'text_required' => $type->textRequired,
                'media_min' => $type->mediaMin,
                'media_max' => isset($limits['media_max']) ? min((int) $limits['media_max'], $type->mediaMax) : $type->mediaMax,
                'thread' => $threads,
                'thread_max_parts' => $threads ? Post::MAX_CHAIN_PARTS + 1 : 1,
            ],
        ]);

        if ($channel->disconnected_at !== null || $channel->status === ChannelStatus::Disconnected) {
            $add('channel_disconnected', "{$channel->name} is no longer connected. Remove it from this post.", 'channel');

            return;
        }

        if ($publisher === null) {
            $add('connector_disabled', "Publishing to {$name} is not available right now.", 'channel');
        } elseif ($channel->status === ChannelStatus::ReconnectRequired) {
            $add('channel_reconnect_required', "{$channel->name} needs to be reconnected before we can post to it.", 'channel');
        } elseif ($channel->status === ChannelStatus::Paused) {
            $add('channel_paused', "{$channel->name} is paused. This post will wait until the channel is resumed.", 'channel', ValidationReport::WARNING);
        } elseif (! $this->registry->inPlan($channel->team, $channel->platform)) {
            $add('connector_not_in_plan', "{$name} is not part of this workspace's plan. This post will wait until the plan includes it.", 'channel', ValidationReport::WARNING);
        }

        if ($type === null) {
            $add('post_type_not_supported', "{$name} cannot publish this kind of post.", 'post_type');

            return;
        }

        $before = count($report->errors($target->id));

        foreach ($content->media as $index => $media) {
            $this->media($add, $media['item'], "media.{$index}");
        }

        $this->violations($add, $type, $request, $limits, 'text', 'media');

        if ($content->chain !== []) {
            if (! $threads) {
                $add('thread_not_supported', "{$name} cannot publish threads yet. Remove the extra parts or this channel.", 'chain');
            } else {
                foreach ($content->chain as $index => $part) {
                    foreach ($part['media'] as $position => $media) {
                        $this->media($add, $media['item'], "chain.{$index}.media.{$position}");
                    }

                    $this->violations($add, $type, $content->partRequest($index), $limits, "chain.{$index}.text", "chain.{$index}.media");
                }
            }
        }

        // The connector's own word on whether it can do this today. Skipped
        // when something above is already wrong, so one problem is not told twice.
        if ($publisher !== null && count($report->errors($target->id)) === $before) {
            try {
                $publisher->plan($request);
            } catch (ConnectorException $e) {
                $code = match (true) {
                    $e->reason === 'not_implemented' && ($request->media !== [] || $this->chainHasMedia($request)) => 'media_type_not_supported',
                    $e->reason === 'not_implemented', $e->reason === null => 'feature_not_available',
                    default => $e->reason,
                };

                $add($code, $e->getMessage(), $e->field ?? ($request->media !== [] ? 'media' : 'text'));
            }
        }
    }

    /**
     * @param  callable(string, string, string, string=, ?int=, ?int=): mixed  $add
     * @param  array<string, mixed>  $limits
     */
    private function violations(callable $add, PostType $type, PublishRequest $request, array $limits, string $textField, string $mediaField): void
    {
        $textMax = isset($limits['text_max']) ? (int) $limits['text_max'] : $type->textMax;

        foreach ($type->violations($request, $limits) as $violation) {
            match ($violation['code']) {
                'text_too_long' => $add('text_too_long', $violation['message'], $textField, ValidationReport::ERROR, $textMax, $type->textLength($request->text)),
                'text_required' => $add('text_required', $violation['message'], $textField),
                'media_required' => $add('media_required', $violation['message'], $mediaField, ValidationReport::ERROR, $type->mediaMin, count($request->media)),
                'too_many_media' => $add('too_many_media', $violation['message'], $mediaField, ValidationReport::ERROR, $type->mediaMax, count($request->media)),
                default => $add($violation['code'], $violation['message'], $textField),
            };
        }
    }

    /**
     * @param  callable(string, string, string, string=, ?int=, ?int=): mixed  $add
     */
    private function media(callable $add, ?MediaItem $item, string $field): void
    {
        if ($item === null) {
            $add('media_not_found', 'A media file on this post is no longer in the library. Remove it or pick another.', $field);
        } elseif (! $item->ready) {
            $add('media_not_ready', 'A media file is still being processed. Try again in a moment.', $field);
        }
    }

    private function chainHasMedia(PublishRequest $request): bool
    {
        foreach ((array) ($request->options['chain'] ?? []) as $part) {
            if (($part['media'] ?? []) !== []) {
                return true;
            }
        }

        return false;
    }

    /**
     * The account's own limits. Read from the channel's metadata: no IO.
     *
     * @return array<string, mixed>
     */
    private function limits(Channel $channel, ?Publisher $publisher): array
    {
        if ($publisher === null) {
            return [];
        }

        try {
            return $publisher->channelLimits($this->contexts->for($channel));
        } catch (\Throwable) {
            return [];
        }
    }
}
