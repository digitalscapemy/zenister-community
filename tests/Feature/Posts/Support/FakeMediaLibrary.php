<?php

namespace Tests\Feature\Posts\Support;

use App\Models\Team;
use App\Posts\MediaItem;
use App\Posts\MediaLibrary;
use Illuminate\Support\Str;

/**
 * The media library for the posts tests: files exist because a test added
 * them, each in one workspace. Keeps the posts tests independent of how the
 * real media library stores things.
 */
class FakeMediaLibrary implements MediaLibrary
{
    /** @var array<string, array{team: int, item: MediaItem}> */
    private array $files = [];

    public function find(Team|int $team, array $ids): array
    {
        $teamId = $team instanceof Team ? $team->id : $team;
        $found = [];

        foreach ($ids as $id) {
            if (isset($this->files[$id]) && $this->files[$id]['team'] === $teamId) {
                $found[$id] = $this->files[$id]['item'];
            }
        }

        return $found;
    }

    /**
     * Add a file to a workspace's library and return its ID.
     */
    public function add(Team $team, string $mime = 'image/jpeg', int $size = 2048, string $bytes = 'IMAGE-BYTES', ?string $alt = null, bool $ready = true, ?int $width = 1200, ?int $height = 800, ?int $durationMs = null, array $probe = []): string
    {
        $id = (string) Str::uuid();

        $this->files[$id] = ['team' => $team->id, 'item' => new MediaItem(
            id: $id,
            kind: str_starts_with($mime, 'video/') ? 'video' : 'image',
            mimeType: $mime,
            sizeBytes: $size,
            width: $width,
            height: $height,
            durationMs: $durationMs,
            altText: $alt,
            ready: $ready,
            name: 'file',
            url: fn () => "https://media.test/{$id}",
            reader: function () use ($bytes) {
                $stream = fopen('php://memory', 'r+');
                fwrite($stream, $bytes);
                rewind($stream);

                return $stream;
            },
            probe: $probe,
        )];

        return $id;
    }

    public function remove(string $id): void
    {
        unset($this->files[$id]);
    }
}
