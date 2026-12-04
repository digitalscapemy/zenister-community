<?php

namespace App\Batch;

use App\Models\Team;
use App\Posts\MediaItem;
use App\Posts\MediaLibrary;

/**
 * The media library, plus stand-ins for media links that have not been
 * imported yet. A link is fetched when the batch is scheduled; until then
 * the row is checked as if the file were there, with the kind of file its
 * address ends in, so "this channel needs a picture" is not said about a
 * row that has one coming.
 */
final class PendingMediaLibrary implements MediaLibrary
{
    private const TYPES = [
        'png' => ['image', 'image/png'],
        'webp' => ['image', 'image/webp'],
        'gif' => ['gif', 'image/gif'],
        'mp4' => ['video', 'video/mp4'],
        'mov' => ['video', 'video/quicktime'],
        'webm' => ['video', 'video/webm'],
        'pdf' => ['document', 'application/pdf'],
    ];

    /** @var array<string, string> stand-in ID => link */
    private array $pending = [];

    public function __construct(private MediaLibrary $library) {}

    /**
     * @param  array<string, string>  $pending  stand-in ID => link
     */
    public function expect(array $pending): void
    {
        $this->pending = $pending;
    }

    public function find(Team|int $team, array $ids): array
    {
        $real = array_values(array_filter($ids, fn (string $id) => ! isset($this->pending[$id])));
        $items = $real === [] ? [] : $this->library->find($team, $real);

        foreach ($ids as $id) {
            if (isset($this->pending[$id])) {
                $items[$id] = self::standIn($id, $this->pending[$id]);
            }
        }

        return $items;
    }

    private static function standIn(string $id, string $url): MediaItem
    {
        $extension = mb_strtolower(pathinfo((string) parse_url($url, PHP_URL_PATH), PATHINFO_EXTENSION));
        [$kind, $mime] = self::TYPES[$extension] ?? ['image', 'image/jpeg'];

        return new MediaItem(
            id: $id,
            kind: $kind,
            mimeType: $mime,
            ready: true,
            name: basename((string) parse_url($url, PHP_URL_PATH)),
            url: fn (): string => $url,
        );
    }
}
