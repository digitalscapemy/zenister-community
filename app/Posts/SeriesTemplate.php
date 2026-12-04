<?php

namespace App\Posts;

use App\Models\Channel;
use App\Models\Post;
use App\Models\PostMedia;
use App\Models\PostSeries;
use App\Models\PostTarget;
use Illuminate\Support\Collection;

/**
 * The content a repeating post's occurrences are written from, kept on the
 * series in the shape App\Actions\Posts\SavePost takes as input: text,
 * media, thread parts, after-publish actions, and each channel with its
 * own text, media, options and post type. Times are not part of it.
 */
final class SeriesTemplate
{
    /**
     * @return array<string, mixed>
     */
    public static function fromPost(Post $post): array
    {
        $media = $post->media()->get();
        $own = $media->whereNull('post_target_id');

        $chain = [];

        foreach ($post->chain() as $index => $part) {
            $chain[] = ['text' => $part['text'], 'media' => self::media($own->where('part', $index + 1))];
        }

        $targets = [];

        foreach ($post->targets()->get() as $target) {
            /** @var PostTarget $target */
            $targets[] = [
                'channel_id' => $target->channel_id,
                'text' => $target->body_override,
                'media' => $target->has_media_override ? self::media($media->where('post_target_id', $target->id)->where('part', 0)) : null,
                'options' => $target->options,
                'post_type' => $target->post_type,
            ];
        }

        return [
            'text' => $post->body,
            'media' => self::media($own->where('part', 0)),
            'chain' => $chain,
            'after_publish' => $post->options['after_publish'] ?? null,
            'targets' => $targets,
        ];
    }

    /**
     * The template as SavePost input for a new occurrence: channels that
     * left the workspace since are left out.
     *
     * @return array<string, mixed>
     */
    public static function forOccurrence(PostSeries $series): array
    {
        $template = $series->template;
        $targets = array_values((array) ($template['targets'] ?? []));

        $connected = Channel::query()
            ->where('team_id', $series->team_id)
            ->connected()
            ->whereIn('id', array_column($targets, 'channel_id'))
            ->pluck('id')
            ->all();

        $template['targets'] = array_values(array_filter($targets, fn (array $target) => in_array($target['channel_id'], $connected, true)));

        return $template;
    }

    /**
     * @param  Collection<int, PostMedia>  $rows
     * @return list<array{media_id: string, alt_text: string|null}>
     */
    private static function media(Collection $rows): array
    {
        return array_values($rows->sortBy('position')
            ->map(fn (PostMedia $row) => ['media_id' => $row->media_id, 'alt_text' => $row->alt_text])
            ->all());
    }
}
