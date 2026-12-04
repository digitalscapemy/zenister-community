<?php

namespace App\Connectors\Runtime;

use App\Connectors\Exceptions\TransientError;
use Closure;
use Illuminate\Support\Facades\Http;
use Throwable;

/**
 * One media file of a post, ready for a connector to fetch or stream.
 */
final readonly class PublishMedia
{
    /**
     * @param  string  $url  A short-lived address a platform can pull the file from.
     * @param  (Closure(): resource)|null  $reader  Opens the file's bytes straight from storage. The engine sets it; without it the bytes are fetched from `$url`.
     * @param  array<string, mixed>  $probe  What the media library measured about a video: `video_codec`, `audio_codec`, `has_audio`, `frame_rate`, `bit_rate`, `rotation`, ... Empty when unknown (no ffprobe on the server); then `width`, `height` and `durationMs` are null too and a connector cannot check its limits.
     * @param  (Closure(int, int): string)|null  $range  Reads `length` bytes from `offset` straight from storage, for chunked uploads. The engine sets it; without it `bytes()` falls back to the reader, then to `$url`.
     */
    public function __construct(
        public string $id,
        public string $url,
        public string $mimeType,
        public ?int $sizeBytes = null,
        public ?string $altText = null,
        public ?int $width = null,
        public ?int $height = null,
        public ?int $durationMs = null,
        public ?Closure $reader = null,
        public array $probe = [],
        public ?Closure $range = null,
    ) {}

    public function isVideo(): bool
    {
        return str_starts_with($this->mimeType, 'video/');
    }

    public function isImage(): bool
    {
        return str_starts_with($this->mimeType, 'image/');
    }

    /**
     * The file's bytes, for platforms that want an upload. Only for files
     * small enough to hold in memory (images); large files need a stream.
     *
     * @throws TransientError when storage does not answer.
     */
    public function contents(): string
    {
        try {
            if ($this->reader !== null) {
                $stream = ($this->reader)();

                try {
                    $bytes = stream_get_contents($stream);
                } finally {
                    fclose($stream);
                }
            } else {
                $bytes = Http::timeout(PlatformHttp::TIMEOUT)->get($this->url)->throw()->body();
            }
        } catch (Throwable) {
            throw new TransientError('The media file could not be read from storage. It will be tried again.');
        }

        if (! is_string($bytes) || $bytes === '') {
            throw new TransientError('The media file could not be read from storage. It will be tried again.');
        }

        return $bytes;
    }

    /**
     * `$length` bytes of the file starting at `$offset`, for platforms that
     * take a large upload in chunks. Fewer bytes come back only at the end
     * of the file.
     *
     * @throws TransientError when storage does not answer.
     */
    public function bytes(int $offset, int $length): string
    {
        try {
            if ($this->range !== null) {
                $bytes = ($this->range)($offset, $length);
            } elseif ($this->reader !== null) {
                $stream = ($this->reader)();

                try {
                    $bytes = self::slice($stream, $offset, $length);
                } finally {
                    fclose($stream);
                }
            } else {
                $bytes = Http::timeout(PlatformHttp::TIMEOUT)
                    ->withHeaders(['Range' => 'bytes='.$offset.'-'.($offset + $length - 1)])
                    ->get($this->url)->throw()->body();
            }
        } catch (Throwable) {
            throw new TransientError('The media file could not be read from storage. It will be tried again.');
        }

        if ($bytes === '') {
            throw new TransientError('The media file could not be read from storage. It will be tried again.');
        }

        return $bytes;
    }

    /**
     * A slice of a stream: seek when it can, read past the start when it cannot.
     *
     * @param  resource  $stream
     */
    private static function slice($stream, int $offset, int $length): string
    {
        if ($offset > 0 && (! stream_get_meta_data($stream)['seekable'] || fseek($stream, $offset) !== 0)) {
            $skipped = 0;

            while ($skipped < $offset && ! feof($stream)) {
                $chunk = fread($stream, max(1, min(1024 * 1024, $offset - $skipped)));

                if ($chunk === false || $chunk === '') {
                    break;
                }

                $skipped += strlen($chunk);
            }
        }

        $bytes = '';

        while (strlen($bytes) < $length && ! feof($stream)) {
            $chunk = fread($stream, max(1, $length - strlen($bytes)));

            if ($chunk === false || $chunk === '') {
                break;
            }

            $bytes .= $chunk;
        }

        return $bytes;
    }
}
