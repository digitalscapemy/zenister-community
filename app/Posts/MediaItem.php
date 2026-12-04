<?php

namespace App\Posts;

use Closure;

/**
 * What the posts module needs to know about one file of the media library.
 */
final readonly class MediaItem
{
    /**
     * @param  string  $kind  image | video | gif | document
     * @param  bool  $ready  Checked and usable in a post.
     * @param  (Closure(): string)|null  $url  A short-lived address of the file.
     * @param  (Closure(): (string|null))|null  $thumbnailUrl
     * @param  (Closure(): resource)|null  $reader  Opens the file's bytes.
     * @param  array<string, mixed>  $probe  What was measured about a video (`media.probe`): codecs, frame rate, bitrate, audio. Empty when unknown.
     * @param  (Closure(int, int): string)|null  $range  Reads `length` bytes from `offset`.
     */
    public function __construct(
        public string $id,
        public string $kind,
        public string $mimeType,
        public int $sizeBytes = 0,
        public ?int $width = null,
        public ?int $height = null,
        public ?int $durationMs = null,
        public ?string $altText = null,
        public bool $ready = true,
        public ?string $name = null,
        public ?Closure $url = null,
        public ?Closure $thumbnailUrl = null,
        public ?Closure $reader = null,
        public array $probe = [],
        public ?Closure $range = null,
    ) {}

    public function url(): string
    {
        return $this->url === null ? '' : ($this->url)();
    }

    public function thumbnailUrl(): ?string
    {
        return $this->thumbnailUrl === null ? null : ($this->thumbnailUrl)();
    }

    /**
     * @return array{id: string, kind: string, mime_type: string, size_bytes: int, width: int|null, height: int|null, duration_ms: int|null, alt_text: string|null, ready: bool, name: string|null, url: string, thumbnail_url: string|null}
     */
    public function toArray(): array
    {
        return [
            'id' => $this->id,
            'kind' => $this->kind,
            'mime_type' => $this->mimeType,
            'size_bytes' => $this->sizeBytes,
            'width' => $this->width,
            'height' => $this->height,
            'duration_ms' => $this->durationMs,
            'alt_text' => $this->altText,
            'ready' => $this->ready,
            'name' => $this->name,
            'url' => $this->url(),
            'thumbnail_url' => $this->thumbnailUrl(),
        ];
    }
}
