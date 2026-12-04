<?php

namespace App\Actions\Media;

use App\Enums\MediaKind;
use App\Enums\MediaStatus;
use App\Enums\TeamPermission;
use App\Exceptions\MediaProblem;
use App\Exceptions\PlanLimitReached;
use App\Media\MediaFailure;
use App\Media\MediaStorage;
use App\Models\Media;
use App\Models\Team;
use App\Models\User;
use App\Support\SafeHttp;
use App\Support\UnsafeUrlException;
use finfo;
use GuzzleHttp\Psr7\UriResolver;
use GuzzleHttp\Psr7\Utils;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

/**
 * Bring a file from a public https link into a workspace's media library
 * (`origin` = url_import), for imports that name media by link.
 *
 * The link is fetched through SafeHttp: https only, never a private or
 * loopback address, every redirect checked again, no credentials sent. The
 * body is streamed to a temporary file and cut off at the size limit. What
 * arrived is then treated exactly like an upload: its type is read from its
 * bytes and it goes through ProcessMedia, so nothing gets into the library
 * this way that could not be uploaded.
 */
class ImportMediaFromUrl
{
    private const CHUNK = 1024 * 1024;

    public function __construct(
        private MediaStorage $storage,
        private StartUpload $uploads,
        private ProcessMedia $process,
    ) {}

    /**
     * @throws AuthorizationException when the member may not add media
     * @throws MediaProblem when the link cannot be fetched or is not a usable file (the message is safe to show)
     * @throws PlanLimitReached when the workspace's storage cannot take it
     */
    public function handle(Team $team, User $user, string $url): Media
    {
        if (! $user->hasTeamPermission($team, TeamPermission::UploadMedia)) {
            throw new AuthorizationException('You are not allowed to add media in this workspace.');
        }

        $path = $this->storage->temporaryFile();

        try {
            $size = $this->download(trim($url), $path);

            $mime = Str::lower((string) (new finfo(FILEINFO_MIME_TYPE))->file($path));
            $kind = MediaKind::forMime($mime);

            if ($kind === null) {
                throw self::problem(MediaFailure::message(MediaFailure::UNSUPPORTED_FORMAT));
            }

            if ($size > $kind->maxBytes()) {
                throw self::problem(MediaFailure::message(MediaFailure::TOO_LARGE));
            }

            $media = DB::transaction(function () use ($team, $user, $url, $mime, $kind, $size) {
                $this->uploads->reserve($team, $size);

                return Media::query()->create([
                    'team_id' => $team->id,
                    'uploaded_by' => $user->id,
                    'origin' => 'url_import',
                    'kind' => $kind->value,
                    'status' => MediaStatus::Processing,
                    'storage_key' => $this->storage->newKey($team->id, $kind->mimes()[$mime]),
                    'original_name' => self::nameFrom($url, $kind->mimes()[$mime]),
                    'mime' => $mime,
                    'size_bytes' => $size,
                ]);
            });

            try {
                $this->store($path, $media->storage_key);
            } catch (Throwable $e) {
                $media->delete();

                throw $e;
            }

            $media = $this->process->handle($media);

            if ($media->status !== MediaStatus::Ready) {
                $reason = MediaFailure::message((string) $media->error_code);
                $media->delete();

                throw self::problem($reason);
            }

            return $media;
        } finally {
            @unlink($path);
        }
    }

    /**
     * Fetch the link into `$path` and return how many bytes arrived.
     *
     * @throws MediaProblem
     */
    private function download(string $url, string $path): int
    {
        $max = (int) config('media.url_import.max_bytes', 100 * 1024 * 1024);
        $response = $this->fetch($url, $max);

        // Every hop of a redirect is checked like the first address.
        for ($hop = 0; $hop < SafeHttp::MAX_REDIRECTS && $response->redirect() && $response->header('Location') !== ''; $hop++) {
            $url = (string) UriResolver::resolve(Utils::uriFor($url), Utils::uriFor($response->header('Location')));
            $response = $this->fetch($url, $max);
        }

        if ($response->redirect()) {
            throw self::problem('That link redirects too many times.');
        }

        if (! $response->successful()) {
            throw self::problem("That link did not give us a file (it answered {$response->status()}).");
        }

        if ((int) $response->header('Content-Length') > $max) {
            throw self::problem(MediaFailure::message(MediaFailure::TOO_LARGE));
        }

        $out = fopen($path, 'wb');

        if ($out === false) {
            throw new RuntimeException('Could not open a temporary file.');
        }

        $size = 0;

        try {
            $body = $response->toPsrResponse()->getBody();

            while (! $body->eof()) {
                $chunk = $body->read(self::CHUNK);

                if ($chunk === '') {
                    break;
                }

                $size += strlen($chunk);

                if ($size > $max) {
                    throw self::problem(MediaFailure::message(MediaFailure::TOO_LARGE));
                }

                fwrite($out, $chunk);
            }
        } catch (MediaProblem $e) {
            throw $e;
        } catch (Throwable) {
            throw self::problem('The download stopped before the file was complete. Try again.');
        } finally {
            fclose($out);
        }

        if ($size === 0) {
            throw self::problem('That link gave us an empty file.');
        }

        return $size;
    }

    /**
     * @throws MediaProblem
     */
    private function fetch(string $url, int $max): Response
    {
        try {
            // Not streamed: a streamed request leaves curl, and with it the pinned addresses.
            // SafeHttp cuts the download off at the limit instead.
            return SafeHttp::pending($url, $max)
                ->timeout((int) config('media.url_import.timeout', 20))
                ->get($url);
        } catch (UnsafeUrlException $e) {
            throw self::problem($e->getMessage());
        } catch (ConnectionException $e) {
            if (SafeHttp::tooLarge($e)) {
                throw self::problem(MediaFailure::message(MediaFailure::TOO_LARGE));
            }

            throw self::problem('We could not reach that link. Check the address and try again.');
        }
    }

    private function store(string $path, string $key): void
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
     * A file name for the library, from the last part of the link.
     */
    private static function nameFrom(string $url, string $extension): string
    {
        $name = rawurldecode(basename((string) parse_url($url, PHP_URL_PATH)));
        $name = trim((string) preg_replace('/[\x00-\x1F\x7F]/u', '', $name));

        return $name === '' ? "imported.{$extension}" : Str::limit($name, 200, '');
    }

    private static function problem(string $message): MediaProblem
    {
        return new MediaProblem('import_failed', $message);
    }
}
