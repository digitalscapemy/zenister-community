<?php

namespace App\Posts;

use App\Models\Media;
use App\Models\Team;
use Illuminate\Support\Facades\Schema;

/**
 * The media library as stored in the `media` table (App\Models\Media).
 * Answers "nothing found" while that module is not installed.
 */
class EloquentMediaLibrary implements MediaLibrary
{
    private ?bool $available = null;

    public function find(Team|int $team, array $ids): array
    {
        $ids = array_values(array_unique(array_filter($ids, fn (string $id) => $id !== '')));

        if ($ids === [] || ! $this->available()) {
            return [];
        }

        $items = [];

        $rows = Media::query()
            ->where('team_id', $team instanceof Team ? $team->id : $team)
            ->whereNull('deleted_at')
            ->whereIn('id', $ids)
            ->get();

        foreach ($rows as $media) {
            $items[(string) $media->getKey()] = $this->item($media);
        }

        return $items;
    }

    private function item(Media $media): MediaItem
    {
        return new MediaItem(
            id: $media->id,
            kind: $media->kind,
            mimeType: $media->mime_type,
            sizeBytes: $media->size_bytes,
            width: $media->width,
            height: $media->height,
            durationMs: $media->duration_ms,
            altText: $media->alt_text,
            ready: $media->isReady(),
            name: $media->original_name,
            url: fn (): string => $media->temporaryUrl(),
            thumbnailUrl: fn (): ?string => $media->thumbnailUrl(),
            reader: fn () => $media->readStream(),
            probe: ($media->probe['video_probe'] ?? null) === 'ok' ? $media->probe : [],
            range: fn (int $offset, int $length): string => $media->readRange($offset, $length),
        );
    }

    private function available(): bool
    {
        return $this->available ??= class_exists(Media::class) && Schema::hasTable('media');
    }
}
