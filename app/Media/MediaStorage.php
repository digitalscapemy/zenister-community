<?php

namespace App\Media;

use App\Exceptions\MediaProblem;
use App\Models\Media;
use Aws\Exception\AwsException;
use Aws\S3\S3ClientInterface;
use DateTimeInterface;
use Illuminate\Filesystem\AwsS3V3Adapter;
use Illuminate\Filesystem\FilesystemAdapter;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * Where media bytes live, and how they get there and back.
 *
 * One disk, `media`, with two shapes:
 * - local (dev, tests, and production until R2 is set up): files under
 *   storage/app/media, uploaded in parts through a signed route of this app
 *   and served through another one;
 * - Cloudflare R2 (S3 API): the browser PUTs the parts straight to R2 with
 *   presigned addresses, and files are served by presigned addresses.
 *
 * Callers never need to know which one is active.
 */
class MediaStorage
{
    /** Folder on the local disk that holds the parts of open uploads. */
    public const PARTS = '.uploads';

    /** @var array<string, mixed> The disk as config/filesystems.php defines it. */
    private array $local;

    public function __construct()
    {
        $this->local = (array) config('filesystems.disks.'.$this->name());
    }

    /**
     * Point the disk at R2 when its settings are complete, at the local
     * disk otherwise. Called at boot and whenever admin settings are
     * applied, so a change in /admin takes effect without a restart.
     */
    public function configure(): void
    {
        $wanted = $this->remoteConfig() ?? $this->local;
        $key = 'filesystems.disks.'.$this->name();

        if (config($key) == $wanted) {
            return;
        }

        config([$key => $wanted]);

        // A disk built from the old settings must not be reused.
        if (app()->resolved('filesystem')) {
            Storage::forgetDisk($this->name());
        }
    }

    public function disk(): FilesystemAdapter
    {
        /** @var FilesystemAdapter $disk */
        $disk = Storage::disk($this->name());

        return $disk;
    }

    /**
     * Whether files are in R2 (true) or on the local disk (false).
     */
    public function isRemote(): bool
    {
        return config('filesystems.disks.'.$this->name().'.driver') === 's3';
    }

    /**
     * A new storage key: random, so it cannot be guessed from anything.
     */
    public function newKey(int $teamId, string $extension): string
    {
        return "w{$teamId}/".Str::lower(Str::random(40)).'.'.$extension;
    }

    /**
     * Open a multipart upload for the media's storage key and return its ID.
     */
    public function startUpload(Media $media): string
    {
        if (! $this->isRemote()) {
            return Str::random(32);
        }

        $result = $this->client()->createMultipartUpload([
            'Bucket' => $this->bucket(),
            'Key' => $media->storage_key,
            'ContentType' => $media->mime,
        ]);

        return (string) $result['UploadId'];
    }

    /**
     * How many parts a file of the given size is uploaded in.
     */
    public function partCount(int $sizeBytes): int
    {
        return max(1, (int) ceil($sizeBytes / $this->partSize()));
    }

    public function partSize(): int
    {
        $size = max(1, (int) config('media.part_size'));

        if ($this->isRemote()) {
            return $size;
        }

        // Parts of a local upload pass through PHP, which refuses a request
        // body larger than post_max_size (0 means no limit).
        $postMax = (int) ini_parse_quantity((string) ini_get('post_max_size'));

        return $postMax > 0 ? min($size, $postMax) : $size;
    }

    /**
     * The size a part must not exceed: the part size, or what is left for
     * the last part.
     */
    public function expectedPartSize(Media $media, int $part): int
    {
        $count = $this->partCount($media->size_bytes);

        return $part < $count
            ? $this->partSize()
            : $media->size_bytes - ($count - 1) * $this->partSize();
    }

    /**
     * One address per part for the browser to PUT the bytes to.
     *
     * @return list<array{part_number: int, url: string}>
     */
    public function partUrls(Media $media, DateTimeInterface $expiresAt): array
    {
        $parts = [];

        for ($number = 1; $number <= $this->partCount($media->size_bytes); $number++) {
            $parts[] = ['part_number' => $number, 'url' => $this->partUrl($media, $number, $expiresAt)];
        }

        return $parts;
    }

    /**
     * Store one part of a local upload and return its ETag (MD5), as S3
     * does. Refuses a part that is larger than it may be.
     *
     * @param  resource  $stream
     */
    public function storePart(Media $media, int $part, $stream): string
    {
        $limit = $this->expectedPartSize($media, $part);
        $buffer = $this->temporaryFile();

        try {
            $handle = $this->open($buffer, 'wb');
            $copied = (int) stream_copy_to_stream($stream, $handle, $limit + 1);
            fclose($handle);

            if ($copied > $limit) {
                throw new MediaProblem('payload_too_large', 'This part is larger than the upload allows.', 413, ['max_bytes' => $limit]);
            }

            $etag = (string) md5_file($buffer);
            $handle = $this->open($buffer, 'rb');

            try {
                $this->disk()->writeStream($this->partPath($media, $part), $handle);
            } finally {
                if (is_resource($handle)) {
                    fclose($handle);
                }
            }

            return $etag;
        } finally {
            @unlink($buffer);
        }
    }

    /**
     * Put the parts together into the final object.
     *
     * @param  list<array{part_number: int, etag: string}>  $parts
     *
     * @throws MediaProblem when a part is missing or does not match
     */
    public function completeUpload(Media $media, array $parts): void
    {
        usort($parts, fn (array $a, array $b) => $a['part_number'] <=> $b['part_number']);

        $expected = range(1, $this->partCount($media->size_bytes));

        if (array_column($parts, 'part_number') !== $expected) {
            throw MediaProblem::uploadIncomplete('The upload is missing parts. Start it again.');
        }

        if ($this->isRemote()) {
            $this->refuseOversizedRemoteParts($media);

            try {
                $this->client()->completeMultipartUpload([
                    'Bucket' => $this->bucket(),
                    'Key' => $media->storage_key,
                    'UploadId' => $media->upload_id,
                    'MultipartUpload' => ['Parts' => array_map(fn (array $part) => [
                        'PartNumber' => $part['part_number'],
                        'ETag' => $part['etag'],
                    ], $parts)],
                ]);
            } catch (AwsException $e) {
                throw MediaProblem::uploadIncomplete('Storage did not accept the upload. Start it again.');
            }

            return;
        }

        $this->assembleLocalParts($media, $parts);
    }

    /**
     * A presigned part address cannot carry a size limit, so a client can send more
     * than it declared. Compare what storage holds with the declared size before the
     * parts become a file, and throw the upload away when it is larger.
     *
     * @throws MediaProblem
     */
    private function refuseOversizedRemoteParts(Media $media): void
    {
        $stored = 0;
        $marker = null;

        try {
            do {
                $page = $this->client()->listParts(array_filter([
                    'Bucket' => $this->bucket(),
                    'Key' => $media->storage_key,
                    'UploadId' => $media->upload_id,
                    'PartNumberMarker' => $marker,
                ], fn ($value) => $value !== null));

                foreach ($page['Parts'] ?? [] as $part) {
                    $stored += (int) ($part['Size'] ?? 0);
                }

                $marker = $page['NextPartNumberMarker'] ?? null;
            } while (($page['IsTruncated'] ?? false) && $marker !== null);
        } catch (AwsException) {
            throw MediaProblem::uploadIncomplete('Storage did not accept the upload. Start it again.');
        }

        if ($stored > $media->size_bytes) {
            $this->abortUpload($media);

            throw new MediaProblem('payload_too_large', 'The upload is larger than the size it declared. Start it again.', 413, ['max_bytes' => $media->size_bytes]);
        }
    }

    /**
     * Throw away an upload that will not be completed.
     */
    public function abortUpload(Media $media): void
    {
        if (! $this->isRemote()) {
            $this->disk()->deleteDirectory(self::PARTS.'/'.$media->id);

            return;
        }

        if ($media->upload_id === null) {
            return;
        }

        try {
            $this->client()->abortMultipartUpload([
                'Bucket' => $this->bucket(),
                'Key' => $media->storage_key,
                'UploadId' => $media->upload_id,
            ]);
        } catch (AwsException) {
            // Already completed, aborted or expired: nothing is left to remove.
        }
    }

    /**
     * A short-lived address for one stored file.
     */
    public function temporaryUrl(string $key, DateTimeInterface $expiresAt, ?string $mime = null): string
    {
        if ($this->isRemote()) {
            // The type we verified, not the one the uploader claimed.
            return $this->disk()->temporaryUrl($key, $expiresAt, array_filter(['ResponseContentType' => $mime]));
        }

        return URL::temporarySignedRoute('media.file', $expiresAt, ['path' => $key]);
    }

    /**
     * `$length` bytes of a stored file from `$offset`. On R2 only that range
     * is fetched; on the local disk the file is opened and sought. Fewer
     * bytes come back only at the end of the file.
     */
    public function readRange(string $key, int $offset, int $length): string
    {
        if ($offset < 0 || $length < 1) {
            return '';
        }

        if ($this->isRemote()) {
            try {
                $result = $this->client()->getObject([
                    'Bucket' => $this->bucket(),
                    'Key' => $this->disk()->path($key),
                    'Range' => 'bytes='.$offset.'-'.($offset + $length - 1),
                ]);
            } catch (AwsException $e) {
                // Asking past the end of the file is an empty answer, not a failure.
                if ($e->getStatusCode() === 416) {
                    return '';
                }

                throw new RuntimeException("Could not read [{$key}] from storage.", 0, $e);
            }

            return (string) $result['Body'];
        }

        $stream = $this->disk()->readStream($key);

        if (! is_resource($stream)) {
            throw new RuntimeException("Could not read [{$key}] from storage.");
        }

        try {
            if ($offset > 0 && fseek($stream, $offset) !== 0) {
                throw new RuntimeException("Could not seek in [{$key}].");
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
        } finally {
            fclose($stream);
        }
    }

    /**
     * Delete stored files. Missing ones are not an error.
     *
     * @param  list<string|null>  $keys
     */
    public function delete(array $keys): void
    {
        $keys = array_values(array_filter($keys));

        if ($keys !== []) {
            $this->disk()->delete($keys);
        }
    }

    /**
     * A new, empty temporary file on this machine. The caller deletes it.
     */
    public function temporaryFile(): string
    {
        $path = tempnam(sys_get_temp_dir(), 'zen-media-');

        if ($path === false) {
            throw new RuntimeException('Could not create a temporary file.');
        }

        return $path;
    }

    private function partUrl(Media $media, int $number, DateTimeInterface $expiresAt): string
    {
        if (! $this->isRemote()) {
            return URL::temporarySignedRoute('media.upload-part', $expiresAt, ['media' => $media->id, 'part' => $number]);
        }

        $client = $this->client();

        $command = $client->getCommand('UploadPart', [
            'Bucket' => $this->bucket(),
            'Key' => $media->storage_key,
            'UploadId' => $media->upload_id,
            'PartNumber' => $number,
        ]);

        return (string) $client->createPresignedRequest($command, $expiresAt)->getUri();
    }

    /**
     * @param  list<array{part_number: int, etag: string}>  $parts
     */
    private function assembleLocalParts(Media $media, array $parts): void
    {
        $disk = $this->disk();
        $buffer = $this->temporaryFile();

        try {
            $out = $this->open($buffer, 'wb');

            foreach ($parts as $part) {
                $path = $this->partPath($media, $part['part_number']);

                if (! $disk->exists($path)) {
                    fclose($out);

                    throw MediaProblem::uploadIncomplete('The upload is missing parts. Start it again.');
                }

                $in = $disk->readStream($path);
                $hash = hash_init('md5');

                while (is_resource($in) && ! feof($in)) {
                    $chunk = (string) fread($in, 1024 * 1024);
                    hash_update($hash, $chunk);
                    fwrite($out, $chunk);
                }

                if (is_resource($in)) {
                    fclose($in);
                }

                if (! hash_equals(hash_final($hash), trim($part['etag'], '"'))) {
                    fclose($out);

                    throw MediaProblem::uploadIncomplete('A part of the upload was damaged on the way. Start it again.');
                }
            }

            fclose($out);

            $handle = $this->open($buffer, 'rb');

            try {
                $disk->writeStream($media->storage_key, $handle);
            } finally {
                if (is_resource($handle)) {
                    fclose($handle);
                }
            }
        } finally {
            @unlink($buffer);
        }

        $disk->deleteDirectory(self::PARTS.'/'.$media->id);
    }

    private function partPath(Media $media, int $part): string
    {
        return self::PARTS."/{$media->id}/{$part}";
    }

    /**
     * @return resource
     */
    private function open(string $path, string $mode)
    {
        $handle = fopen($path, $mode);

        if ($handle === false) {
            throw new RuntimeException("Could not open [{$path}].");
        }

        return $handle;
    }

    /**
     * The R2 disk, or null when R2 is not (fully) set up or switched off.
     *
     * @return array<string, mixed>|null
     */
    private function remoteConfig(): ?array
    {
        if (config('media.driver') === 'local') {
            return null;
        }

        $r2 = (array) config('services.r2');

        foreach (['account_id', 'access_key_id', 'secret_access_key', 'bucket'] as $required) {
            if (! is_string($r2[$required] ?? null) || $r2[$required] === '') {
                return null;
            }
        }

        return [
            'driver' => 's3',
            'key' => $r2['access_key_id'],
            'secret' => $r2['secret_access_key'],
            'region' => 'auto',
            'bucket' => $r2['bucket'],
            'endpoint' => "https://{$r2['account_id']}.r2.cloudflarestorage.com",
            'use_path_style_endpoint' => true,
            'visibility' => 'private',
            // R2 does not implement the checksums newer AWS SDKs add by default.
            'request_checksum_calculation' => 'when_required',
            'response_checksum_validation' => 'when_required',
            'throw' => true,
            'report' => false,
        ];
    }

    private function client(): S3ClientInterface
    {
        $disk = $this->disk();

        if (! $disk instanceof AwsS3V3Adapter) {
            throw new RuntimeException('The media disk is not an S3 disk.');
        }

        return $disk->getClient();
    }

    private function bucket(): string
    {
        return (string) config('filesystems.disks.'.$this->name().'.bucket');
    }

    private function name(): string
    {
        return (string) config('media.disk', 'media');
    }
}
