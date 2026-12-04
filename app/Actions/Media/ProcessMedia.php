<?php

namespace App\Actions\Media;

use App\Audit\Audit;
use App\Entitlements\Entitlements;
use App\Enums\MediaKind;
use App\Enums\MediaStatus;
use App\Exceptions\PlanLimitReached;
use App\Media\ImageTools;
use App\Media\MediaFailure;
use App\Media\MediaStorage;
use App\Media\VideoTools;
use App\Models\Media;
use App\Models\MediaVariant;
use App\Webhooks\WebhookEvents;
use finfo;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Throwable;

/**
 * Check a file that has just arrived in storage and make it usable:
 *
 * 1. read its real type from its bytes (the client's claim is ignored) and
 *    refuse anything not on the allow-list;
 * 2. hold its real size against the per-kind cap and the plan's storage;
 * 3. images: read the size, take the location out of JPEG metadata, make
 *    the thumbnail;
 * 4. videos: read size, duration, codecs, frame rate, bitrate and audio
 *    with ffprobe, refuse a file without a picture track, and take a
 *    poster frame as the thumbnail;
 * 5. record the checksum and mark it `ready`.
 *
 * The thumbnail or poster counts towards the workspace's storage like the
 * file itself (`media.variants_bytes`). It is a few kilobytes and is not
 * held against the plan's limit before it is made: a file that fits is
 * never refused for its preview.
 *
 * A file that fails a check is deleted and the row is marked `failed` with
 * the reason. Where ffprobe is missing (VideoTools::available() is false)
 * videos are stored without their facts: `probe.video_probe` says
 * "unavailable" and connectors cannot check them against platform limits.
 */
class ProcessMedia
{
    /** How much of the file is read to recognise its type. */
    private const HEAD_BYTES = 512 * 1024;

    public function __construct(
        private MediaStorage $storage,
        private ImageTools $images,
        private VideoTools $videos,
        private StartUpload $uploads,
        private Entitlements $entitlements,
    ) {}

    public function handle(Media $media): Media
    {
        if ($media->status !== MediaStatus::Processing) {
            return $media;
        }

        $this->raiseMemoryLimit();

        $temporary = [];

        try {
            $attributes = $this->examine($media, $temporary);
        } catch (MediaFailure $e) {
            return $this->fail($media, $e->errorCode);
        } catch (Throwable $e) {
            report($e);

            return $this->fail($media, MediaFailure::PROCESSING_FAILED);
        } finally {
            foreach ($temporary as $path) {
                @unlink($path);
            }
        }

        $media->forceFill([...$attributes, 'status' => MediaStatus::Ready, 'error_code' => null])->save();
        $media->unsetRelation('thumbnail');
        // The thumbnail or poster made on the way counts towards storage (MediaVariant keeps the column).
        $media->setAttribute('variants_bytes', (int) $media->variants()->sum('size_bytes'))->syncOriginalAttribute('variants_bytes');

        $this->entitlements->forget($media->team_id);

        // Outbound webhook `media.ready`.
        app(WebhookEvents::class)->mediaProcessed($media);

        Audit::record('media.uploaded', $media, [
            'name' => $media->original_name,
            'kind' => $media->kind,
            'mime' => $media->mime,
            'size_bytes' => $media->size_bytes,
        ], team: $media->team, summary: $media->original_name, actor: $media->uploader);

        return $media;
    }

    /**
     * Run the checks and return what was learned about the file.
     *
     * @param  list<string>  $temporary  Temporary files to remove afterwards.
     * @return array<string, mixed>
     *
     * @throws MediaFailure
     */
    private function examine(Media $media, array &$temporary): array
    {
        $disk = $this->storage->disk();

        if (! $disk->exists($media->storage_key)) {
            throw new MediaFailure(MediaFailure::CORRUPT_FILE);
        }

        $size = $disk->size($media->storage_key);

        if ($size < 1) {
            throw new MediaFailure(MediaFailure::CORRUPT_FILE);
        }

        $head = $this->head($media);
        $mime = (string) (new finfo(FILEINFO_MIME_TYPE))->buffer($head);
        $kind = MediaKind::forMime($mime);

        if ($kind === null) {
            throw new MediaFailure(MediaFailure::UNSUPPORTED_FORMAT);
        }

        if ($size > $kind->maxBytes()) {
            throw new MediaFailure(MediaFailure::TOO_LARGE);
        }

        $this->ensureStorageFor($media, $size);

        $attributes = [
            'kind' => $kind->value,
            'mime' => $mime,
            'size_bytes' => $size,
            'width' => null,
            'height' => null,
            'duration_ms' => null,
            'probe' => null,
        ];

        if ($kind === MediaKind::Image || $kind === MediaKind::Gif) {
            return [...$attributes, ...$this->examineImage($media, $mime, $temporary)];
        }

        if ($kind === MediaKind::Document && ! str_contains(substr($head, 0, 1024), '%PDF-')) {
            throw new MediaFailure(MediaFailure::CORRUPT_FILE);
        }

        if ($kind === MediaKind::Video) {
            if (! $this->videos->available()) {
                // No ffprobe on this machine: size, duration and poster stay empty.
                return [...$attributes, 'probe' => ['video_probe' => 'unavailable'], 'checksum' => $this->checksum($media)];
            }

            return [...$attributes, ...$this->examineVideo($media, $mime, $temporary)];
        }

        return [...$attributes, 'checksum' => $this->checksum($media)];
    }

    /**
     * @param  list<string>  $temporary
     * @return array<string, mixed>
     *
     * @throws MediaFailure
     */
    private function examineImage(Media $media, string $mime, array &$temporary): array
    {
        $path = $temporary[] = $this->download($media);

        $info = $this->images->inspect($path);

        if ($info === null) {
            throw new MediaFailure(MediaFailure::CORRUPT_FILE);
        }

        // Two readers disagreeing about the type means a crafted file.
        if ($info['mime'] !== $mime) {
            throw new MediaFailure(MediaFailure::UNSUPPORTED_FORMAT);
        }

        if ((int) config('media.max_image_pixels') < $info['width'] * $info['height']) {
            throw new MediaFailure(MediaFailure::TOO_LARGE);
        }

        $probe = [];

        if ($mime === 'image/jpeg' && $this->images->hasLocation($path)) {
            if (! $this->images->stripJpegMetadata($path) || $this->images->hasLocation($path)) {
                throw new MediaFailure(MediaFailure::CORRUPT_FILE);
            }

            $this->upload($path, $media->storage_key);
            $probe['location_removed'] = true;
        }

        if ($this->storeThumbnail($media, $path, $mime, $info['orientation'], $temporary) === null) {
            throw new MediaFailure(MediaFailure::CORRUPT_FILE);
        }

        clearstatcache(true, $path);

        return [
            'size_bytes' => (int) filesize($path),
            'width' => $info['width'],
            'height' => $info['height'],
            'probe' => $probe === [] ? null : $probe,
            'checksum' => (string) hash_file('sha256', $path),
        ];
    }

    /**
     * @param  list<string>  $temporary
     * @return array<string, mixed>
     *
     * @throws MediaFailure
     */
    private function examineVideo(Media $media, string $mime, array &$temporary): array
    {
        $path = $temporary[] = $this->download($media);

        $facts = $this->videos->probe($path, $mime);

        $probe = [...$facts['probe'], 'video_probe' => 'ok', 'poster' => false];

        if ($this->videos->canMakePosters()) {
            $framePath = $temporary[] = $this->storage->temporaryFile();

            // A video that plays but gives no frame still is usable: it just has no preview.
            if ($this->videos->poster($path, $mime, $framePath, $facts['duration_ms'])) {
                $probe['poster'] = $this->storeThumbnail($media, $framePath, 'image/jpeg', 1, $temporary) !== null;
            }
        }

        return [
            'width' => $facts['width'],
            'height' => $facts['height'],
            'duration_ms' => $facts['duration_ms'],
            'probe' => $probe,
            'checksum' => (string) hash_file('sha256', $path),
        ];
    }

    /**
     * Make the small preview of an image (or of a video's poster frame) and
     * keep it as the media's `thumb` variant. Null when it could not be made.
     *
     * @param  list<string>  $temporary
     * @return array{width: int, height: int}|null
     */
    private function storeThumbnail(Media $media, string $source, string $mime, int $orientation, array &$temporary): ?array
    {
        $thumbnailPath = $temporary[] = $this->storage->temporaryFile();

        $thumbnail = $this->images->thumbnail(
            $source,
            $thumbnailPath,
            $mime,
            $orientation,
            (int) config('media.thumbnail.size'),
            (int) config('media.thumbnail.quality'),
        );

        if ($thumbnail === null) {
            return null;
        }

        $thumbnailKey = preg_replace('/.[a-z0-9]+$/', '', $media->storage_key).'.thumb.webp';
        $this->upload($thumbnailPath, $thumbnailKey);

        MediaVariant::query()->updateOrCreate(
            ['media_id' => $media->id, 'profile' => Media::THUMBNAIL],
            [
                'status' => MediaVariant::READY,
                'storage_key' => $thumbnailKey,
                'mime' => 'image/webp',
                'size_bytes' => (int) filesize($thumbnailPath),
                'width' => $thumbnail['width'],
                'height' => $thumbnail['height'],
            ],
        );

        return $thumbnail;
    }

    /**
     * The upload may turn out larger than was declared when it started.
     * Then the difference has to fit into the plan's storage too.
     *
     * @throws MediaFailure
     */
    private function ensureStorageFor(Media $media, int $size): void
    {
        if ($size <= $media->size_bytes) {
            return;
        }

        try {
            DB::transaction(fn () => $this->uploads->reserve($media->team, $size, except: $media));
        } catch (PlanLimitReached) {
            throw new MediaFailure(MediaFailure::STORAGE_FULL);
        }
    }

    /**
     * Mark the media as failed and remove what was stored for it.
     */
    private function fail(Media $media, string $code): Media
    {
        try {
            $this->storage->delete([$media->storage_key, ...$media->variantKeys()]);
        } catch (Throwable $e) {
            report($e);
        }

        // A query delete, so MediaVariant does not hear of it: the count is put right here.
        $media->variants()->delete();
        $media->forceFill(['status' => MediaStatus::Failed, 'error_code' => $code, 'variants_bytes' => 0])->save();
        $media->unsetRelation('variants')->unsetRelation('thumbnail');

        $this->entitlements->forget($media->team_id);

        // Outbound webhook `media.failed`.
        app(WebhookEvents::class)->mediaProcessed($media);

        return $media;
    }

    /**
     * The first bytes of the stored file.
     */
    private function head(Media $media): string
    {
        $stream = $media->readStream();
        $head = '';

        while (strlen($head) < self::HEAD_BYTES && ! feof($stream)) {
            $chunk = fread($stream, self::HEAD_BYTES - strlen($head));

            if ($chunk === false || $chunk === '') {
                break;
            }

            $head .= $chunk;
        }

        fclose($stream);

        return $head;
    }

    /**
     * Copy the stored file to a temporary file on this machine.
     */
    private function download(Media $media): string
    {
        $path = $this->storage->temporaryFile();
        $target = fopen($path, 'wb');

        if ($target === false) {
            throw new RuntimeException('Could not open a temporary file.');
        }

        $stream = $media->readStream();
        stream_copy_to_stream($stream, $target);
        fclose($stream);
        fclose($target);

        return $path;
    }

    private function upload(string $path, string $key): void
    {
        $handle = fopen($path, 'rb');

        if ($handle === false) {
            throw new RuntimeException('Could not open a temporary file.');
        }

        try {
            $this->storage->disk()->writeStream($key, $handle);
        } finally {
            if (is_resource($handle)) {
                fclose($handle);
            }
        }
    }

    /**
     * SHA-256 of the stored file, read as a stream.
     */
    private function checksum(Media $media): string
    {
        $stream = $media->readStream();
        $hash = hash_init('sha256');

        hash_update_stream($hash, $stream);
        fclose($stream);

        return hash_final($hash);
    }

    /**
     * Decoding a large photo needs more memory than a normal request.
     */
    private function raiseMemoryLimit(): void
    {
        $wanted = (string) config('media.memory_limit');

        if ($wanted !== '' && ini_parse_quantity($wanted) > ini_parse_quantity((string) ini_get('memory_limit')) && ini_get('memory_limit') !== '-1') {
            @ini_set('memory_limit', $wanted);
        }
    }
}
