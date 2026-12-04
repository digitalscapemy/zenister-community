<?php

namespace App\Mcp\Support;

use App\Actions\Media\CompleteUpload;
use App\Actions\Media\StartUpload;
use App\Enums\MediaKind;
use App\Media\MediaStorage;
use App\Models\Media;
use App\Models\Team;
use App\Models\User;
use App\Support\SafeHttp;
use App\Support\UnsafeUrlException;
use finfo;
use GuzzleHttp\Psr7\UriResolver;
use GuzzleHttp\Psr7\Utils;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Throwable;

/**
 * Put a file from a public address into a workspace's media library.
 *
 * The download goes through SafeHttp (https, public hosts only, every
 * redirect checked again) and stops at the size cap. The file then enters
 * the library the same way an upload from the browser does: StartUpload
 * (type, size and storage space), the parts, CompleteUpload (which reads
 * the real type from the bytes and makes the thumbnail). Nothing here
 * decides what a valid file is.
 */
class MediaImporter
{
    private const MAX_REDIRECTS = 3;

    public function __construct(
        private StartUpload $start,
        private CompleteUpload $complete,
        private MediaStorage $storage,
    ) {}

    /**
     * @throws ToolError|UnsafeUrlException
     */
    public function import(Team $team, User $user, string $url, ?string $filename = null, ?string $altText = null): Media
    {
        $path = $this->storage->temporaryFile();

        try {
            $size = $this->download($url, $path);

            if ($size === 0) {
                throw new ToolError('import_failed', 'That address returned an empty file.', 422);
            }

            $mime = strtolower((string) (new finfo(FILEINFO_MIME_TYPE))->file($path));

            if (MediaKind::forMime($mime) === null) {
                throw new ToolError(
                    'unsupported_media_type',
                    'That address does not hold a file Zenister can use. It must be a JPEG, PNG, WebP or GIF image, an MP4, MOV or WebM video, or a PDF (a web page that shows an image is not the image itself).',
                    422,
                    ['content_type' => $mime],
                );
            }

            $media = $this->start->handle($team, $user, $filename ?? self::nameFrom($url), $mime, $size);

            try {
                $media = $this->complete->handle($media, $this->sendParts($media, $path));
            } catch (Throwable $e) {
                $this->storage->abortUpload($media);
                $media->delete();

                throw $e;
            }
        } finally {
            @unlink($path);
        }

        $altText = trim((string) $altText);

        // The same value App\Actions\Media\ImportMediaFromUrl writes for a file brought in by link.
        $media->forceFill(['origin' => 'url_import', ...($altText === '' ? [] : ['alt_text' => Str::limit($altText, 1000, '')])])->save();

        return $media->refresh();
    }

    /**
     * Download to `$path`, following checked redirects, and return the size.
     *
     * @throws ToolError|UnsafeUrlException
     */
    private function download(string $url, string $path): int
    {
        $limit = max(1, (int) config('mcp.import_max_bytes'));

        try {
            $response = $this->get($url, $limit);

            for ($hop = 0; $hop < self::MAX_REDIRECTS && $response->redirect(); $hop++) {
                $location = $response->header('Location');

                if ($location === '') {
                    break;
                }

                $url = (string) UriResolver::resolve(Utils::uriFor($url), Utils::uriFor($location));
                $response = $this->get($url, $limit);
            }
        } catch (ConnectionException $e) {
            if (SafeHttp::tooLarge($e)) {
                throw self::tooLarge($limit);
            }

            throw new ToolError('import_failed', 'That address could not be reached.', 422);
        }

        if ($response->redirect()) {
            throw new UnsafeUrlException('That address redirects too many times.');
        }

        if (! $response->successful()) {
            throw new ToolError('import_failed', "That address answered with an error ({$response->status()}). It must be reachable without signing in.", 422);
        }

        if ((int) $response->header('Content-Length') > $limit) {
            throw self::tooLarge($limit);
        }

        $body = $response->toPsrResponse()->getBody();
        $file = fopen($path, 'wb');

        if ($file === false) {
            throw new ToolError('import_failed', 'The file could not be saved.', 500);
        }

        $size = 0;

        try {
            while (! $body->eof()) {
                $chunk = $body->read(1024 * 1024);
                $size += strlen($chunk);

                if ($size > $limit) {
                    throw self::tooLarge($limit);
                }

                fwrite($file, $chunk);
            }
        } finally {
            fclose($file);
        }

        return $size;
    }

    /**
     * @throws UnsafeUrlException|ConnectionException
     */
    private function get(string $url, int $limit): Response
    {
        // Not streamed: a streamed request leaves curl, and with it the pinned addresses.
        // SafeHttp cuts the download off at the limit instead.
        return SafeHttp::pending($url, $limit)
            ->timeout(120)
            ->withHeaders(['Accept' => '*/*'])
            ->get($url);
    }

    /**
     * Hand the file to storage part by part, as a browser would.
     *
     * @return list<array{part_number: int, etag: string}>
     */
    private function sendParts(Media $media, string $path): array
    {
        $file = fopen($path, 'rb');

        if ($file === false) {
            throw new ToolError('import_failed', 'The file could not be read back.', 500);
        }

        $parts = [];

        try {
            $urls = $this->storage->isRemote()
                ? $this->storage->partUrls($media, now()->addMinutes((int) config('media.upload_ttl')))
                : [];

            for ($number = 1; $number <= $this->storage->partCount($media->size_bytes); $number++) {
                $length = $this->storage->expectedPartSize($media, $number);

                if (! $this->storage->isRemote()) {
                    $part = fopen('php://temp', 'w+b');

                    if ($part === false) {
                        throw new ToolError('import_failed', 'The file could not be saved.', 500);
                    }

                    stream_copy_to_stream($file, $part, $length);
                    rewind($part);

                    try {
                        $etag = $this->storage->storePart($media, $number, $part);
                    } finally {
                        fclose($part);
                    }
                } else {
                    // On R2 a part goes to its presigned address, the same one a browser would PUT to.
                    $sent = Http::timeout(300)->withBody((string) fread($file, max(1, $length)), $media->mime)->put($urls[$number - 1]['url']);

                    if (! $sent->successful()) {
                        throw new ToolError('import_failed', 'Storage did not accept the file. Try again.', 502);
                    }

                    $etag = $sent->header('ETag');
                }

                $parts[] = ['part_number' => $number, 'etag' => $etag];
            }
        } finally {
            fclose($file);
        }

        return $parts;
    }

    private static function nameFrom(string $url): string
    {
        $name = basename((string) parse_url($url, PHP_URL_PATH));

        return $name === '' ? 'imported-file' : rawurldecode($name);
    }

    private static function tooLarge(int $limit): ToolError
    {
        return new ToolError(
            'payload_too_large',
            'That file is larger than an import allows ('.(int) round($limit / 1024 / 1024).' MB). The user can upload it in Zenister instead.',
            413,
            ['max_bytes' => $limit],
        );
    }
}
