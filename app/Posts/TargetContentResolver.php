<?php

namespace App\Posts;

use App\Models\Post;
use App\Models\PostMedia;
use App\Models\PostTarget;

/**
 * Works out what a target publishes: the channel's own caption and media
 * when it has them, else the post's; plus the post's thread parts.
 */
class TargetContentResolver
{
    public function __construct(private MediaLibrary $library) {}

    public function for(PostTarget $target, ?Post $post = null): TargetContent
    {
        $post ??= $target->post;
        $rows = $post->media;

        $items = $this->library->find($post->team_id, array_values(array_unique($rows->map(fn (PostMedia $row) => $row->media_id)->all())));

        $pick = fn (?string $targetId, int $part): array => array_values($rows
            ->filter(fn (PostMedia $row) => $row->post_target_id === $targetId && $row->part === $part)
            ->sortBy('position')
            ->map(fn (PostMedia $row) => ['row' => $row, 'item' => $items[$row->media_id] ?? null])
            ->all());

        $chain = [];

        foreach ($post->chain() as $index => $part) {
            $chain[] = ['text' => $part['text'], 'media' => $pick(null, $index + 1)];
        }

        return new TargetContent(
            target: $target,
            text: (string) ($target->body_override ?? $post->body ?? ''),
            media: $target->has_media_override ? $pick($target->id, 0) : $pick(null, 0),
            chain: $chain,
        );
    }
}
