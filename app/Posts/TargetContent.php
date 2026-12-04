<?php

namespace App\Posts;

use App\Connectors\Runtime\PublishMedia;
use App\Connectors\Runtime\PublishRequest;
use App\Models\PostMedia;
use App\Models\PostTarget;

/**
 * What one target will actually publish, after overrides are applied: its
 * text, its media and the thread parts that follow. Built by
 * TargetContentResolver; turned into a connector's PublishRequest here.
 */
final readonly class TargetContent
{
    /**
     * @param  list<array{row: PostMedia, item: MediaItem|null}>  $media  `item` null = the file is gone from the library.
     * @param  list<array{text: string, media: list<array{row: PostMedia, item: MediaItem|null}>}>  $chain  Follow-up parts of a thread.
     */
    public function __construct(
        public PostTarget $target,
        public string $text,
        public array $media,
        public array $chain,
    ) {}

    /**
     * The connector request for the whole target. Thread parts travel in
     * `options['chain']` as `['text' => string, 'media' => list<PublishMedia>]`.
     */
    public function toRequest(): PublishRequest
    {
        $options = $this->target->options ?? [];
        unset($options['chain']);

        if ($this->chain !== []) {
            $options['chain'] = array_map(fn (array $part) => [
                'text' => $part['text'],
                'media' => self::publishMedia($part['media']),
            ], $this->chain);
        }

        return new PublishRequest(
            idempotencyKey: $this->target->id,
            text: $this->text,
            media: self::publishMedia($this->media),
            options: $options,
            postType: $this->target->post_type,
        );
    }

    /**
     * One thread part on its own, to measure it against the channel's limits.
     */
    public function partRequest(int $index): PublishRequest
    {
        return new PublishRequest(
            idempotencyKey: $this->target->id,
            text: $this->chain[$index]['text'],
            media: self::publishMedia($this->chain[$index]['media']),
            postType: $this->target->post_type,
        );
    }

    /**
     * @param  list<array{row: PostMedia, item: MediaItem|null}>  $media
     * @return list<PublishMedia>
     */
    private static function publishMedia(array $media): array
    {
        $files = [];

        foreach ($media as ['row' => $row, 'item' => $item]) {
            if ($item === null) {
                continue;
            }

            $files[] = new PublishMedia(
                id: $item->id,
                url: $item->url(),
                mimeType: $item->mimeType,
                sizeBytes: $item->sizeBytes,
                altText: $row->alt_text ?? $item->altText,
                width: $item->width,
                height: $item->height,
                durationMs: $item->durationMs,
                reader: $item->reader,
                probe: $item->probe,
                range: $item->range,
            );
        }

        return $files;
    }
}
