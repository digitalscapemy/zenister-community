<?php

namespace App\Blog;

use App\Support\SafeHttp;
use App\Support\UnsafeUrlException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use InvalidArgumentException;

/**
 * Pictures of the blog: covers and images inside posts. They live under
 * `blog/` on the `media` disk (local, or R2 once that is set up) and are
 * served to anybody by the blog.image route.
 */
final class BlogImages
{
    public const DIRECTORY = 'blog';

    public const MAX_BYTES = 8 * 1024 * 1024;

    /** @var array<string, string> mime type => extension */
    public const TYPES = [
        'image/jpeg' => 'jpg',
        'image/png' => 'png',
        'image/webp' => 'webp',
        'image/gif' => 'gif',
        'image/avif' => 'avif',
    ];

    public static function disk(): string
    {
        $disk = config('media.disk');

        return is_string($disk) && $disk !== '' ? $disk : 'media';
    }

    /**
     * Store image bytes and return the path.
     *
     * @throws InvalidArgumentException when it is not a picture we take
     */
    public static function store(string $bytes): string
    {
        if ($bytes === '') {
            throw new InvalidArgumentException('The image is empty.');
        }

        if (strlen($bytes) > self::MAX_BYTES) {
            throw new InvalidArgumentException('The image is larger than 8 MB.');
        }

        $mime = (new \finfo(FILEINFO_MIME_TYPE))->buffer($bytes);
        $extension = is_string($mime) ? (self::TYPES[$mime] ?? null) : null;

        if ($extension === null) {
            throw new InvalidArgumentException('Only JPEG, PNG, WebP, GIF and AVIF images can be used.');
        }

        $path = self::DIRECTORY.'/'.Str::lower((string) Str::ulid()).'.'.$extension;

        Storage::disk(self::disk())->put($path, $bytes);

        return $path;
    }

    /**
     * Download a public https image and store it.
     *
     * @throws InvalidArgumentException
     */
    public static function fromUrl(string $url): string
    {
        if (! str_starts_with(strtolower($url), 'https://')) {
            throw new InvalidArgumentException('Give an https:// address.');
        }

        try {
            $response = SafeHttp::get($url);
        } catch (UnsafeUrlException $e) {
            throw new InvalidArgumentException($e->getMessage());
        } catch (ConnectionException) {
            throw new InvalidArgumentException('That address could not be reached.');
        }

        if (! $response->successful()) {
            throw new InvalidArgumentException("That address answered {$response->status()}, not an image.");
        }

        return self::store($response->body());
    }

    /**
     * Store a base64 image, with or without a `data:image/...;base64,` prefix.
     *
     * @throws InvalidArgumentException
     */
    public static function fromBase64(string $data): string
    {
        $data = (string) preg_replace('/^data:[^;,]+;base64,/', '', trim($data));
        $bytes = base64_decode($data, true);

        if ($bytes === false) {
            throw new InvalidArgumentException('That is not valid base64.');
        }

        return self::store($bytes);
    }

    public static function url(string $path): string
    {
        $file = Str::after($path, self::DIRECTORY.'/');

        // The public blog pages come with the cloud edition (App\Support\Cloud).
        return Route::has('blog.image') ? route('blog.image', ['path' => $file]) : url('blog/images/'.$file);
    }

    /** Whether a path is one of ours, so nothing else on the disk can be reached. */
    public static function isBlogPath(string $path): bool
    {
        return preg_match('#^'.self::DIRECTORY.'/[a-z0-9]{26}\.(jpg|png|webp|gif|avif)$#', $path) === 1;
    }

    public static function delete(?string $path): void
    {
        if ($path !== null && self::isBlogPath($path)) {
            Storage::disk(self::disk())->delete($path);
        }
    }
}
