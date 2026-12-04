<?php

namespace App\Flows;

use App\Flows\Contracts\IncomingMessage;
use App\Models\Channel;
use App\Models\Post;
use App\Models\PostTarget;
use App\Models\Source;
use App\Models\SourceItem;
use Illuminate\Support\Str;

/**
 * Builds the TriggerContext of each kind of trigger from the records it is
 * about.
 */
final class TriggerContexts
{
    /** The key under which a post made by a flow remembers where it came from (`posts.metadata`). */
    public const POST_METADATA = 'flow';

    public static function forItem(Source $source, SourceItem $item): TriggerContext
    {
        return new TriggerContext(
            TriggerType::SourceItemFound,
            "item:{$item->id}",
            'New item: '.Str::limit((string) ($item->title ?? $item->url ?? 'Untitled'), 120),
            [
                'item.title' => (string) $item->title,
                'item.link' => (string) $item->url,
                'item.summary' => (string) $item->summary,
                'item.author' => (string) $item->author,
                'item.published_at' => $item->published_at?->toIso8601String() ?? '',
                'feed.name' => (string) ($source->title ?? $source->url),
            ],
            [
                'source_id' => $source->id,
                'text' => trim($item->title."\n".$item->summary),
                'has_image' => $item->image_url !== null && $item->image_url !== '',
            ],
            [
                'source_item_id' => $item->id,
                'image_url' => $item->image_url,
            ],
        );
    }

    /**
     * A target that went out, or one that failed for good.
     */
    public static function forTarget(PostTarget $target, Post $post, Channel $channel, TriggerType $type): TriggerContext
    {
        $text = (string) ($target->body_override ?? $post->body);
        $failed = $type === TriggerType::PostFailed;

        $variables = [
            'post.text' => $text,
            'channel.name' => $channel->name,
            'channel.platform' => $channel->platform,
        ];

        if ($failed) {
            $variables['error.message'] = (string) $target->error_message;
            $variables['error.class'] = (string) $target->error_class?->value;
        } else {
            $variables['post.url'] = (string) $target->external_url;
            $variables['post.published_at'] = $target->published_at?->toIso8601String() ?? '';
        }

        return new TriggerContext(
            $type,
            // A target that fails, is fixed and fails again is a new event.
            $failed ? "target_failed:{$target->id}:".($target->updated_at?->getTimestamp() ?? 0) : "target_published:{$target->id}",
            ($failed ? 'Failed on ' : 'Published on ').$channel->name.': '.Str::limit($text, 100),
            $variables,
            [
                'channel_id' => $channel->id,
                'platform' => $channel->platform,
                'text' => $text,
                'error_class' => $target->error_class?->value,
                'origin' => $post->origin,
                'published_at' => $target->published_at?->toIso8601String(),
            ],
            [
                'post_id' => $post->id,
                'target_id' => $target->id,
            ],
            self::chainOf($post),
        );
    }

    public static function forMessage(IncomingMessage $message, Channel $channel): TriggerContext
    {
        return new TriggerContext(
            TriggerType::MessageKeywordMatched,
            "message:{$message->messageId()}",
            ($message->kind() === IncomingMessage::DM ? 'Message from ' : 'Comment from ')
                .($message->authorName() ?? 'someone').': '.Str::limit($message->text(), 100),
            [
                'message.text' => $message->text(),
                'message.author' => (string) $message->authorName(),
                'message.kind' => $message->kind(),
                'channel.name' => $channel->name,
                'channel.platform' => $channel->platform,
                'post.url' => (string) $message->postUrl(),
            ],
            [
                'channel_id' => $channel->id,
                'platform' => $channel->platform,
                'text' => $message->text(),
                'kind' => $message->kind(),
            ],
            [
                'thread_id' => $message->threadId(),
                'message_id' => $message->messageId(),
            ],
            [],
            $channel->id.':'.$message->authorId(),
        );
    }

    /**
     * The flows whose work led to a post: empty for a post a person, the
     * API or a series made.
     *
     * @return list<string>
     */
    public static function chainOf(Post $post): array
    {
        $chain = $post->metadata[self::POST_METADATA]['chain'] ?? [];

        return is_array($chain) ? array_values(array_filter($chain, 'is_string')) : [];
    }
}
