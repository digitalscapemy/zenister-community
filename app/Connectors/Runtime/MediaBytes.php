<?php

namespace App\Connectors\Runtime;

use App\Connectors\Exceptions\TransientError;
use Illuminate\Support\Facades\Http;
use Throwable;

/**
 * Opens a media file as a stream, for platforms that take a streamed upload
 * of the whole file: a large video is never held in memory. For an upload
 * in pieces, see `PublishMedia::bytes()`.
 */
final class MediaBytes
{
    /** Longest a single read from storage may take. */
    private const TIMEOUT = 120;

    /**
     * The whole file as a stream, for a streamed upload. The caller closes it.
     *
     * @return resource
     *
     * @throws TransientError when storage does not answer.
     */
    public static function stream(PublishMedia $media)
    {
        try {
            if ($media->reader !== null) {
                $stream = ($media->reader)();
            } else {
                $stream = Http::timeout(self::TIMEOUT)
                    ->withOptions(['stream' => true])
                    ->get($media->url)
                    ->throw()
                    ->toPsrResponse()
                    ->getBody()
                    ->detach();
            }
        } catch (Throwable) {
            throw self::unreadable();
        }

        if (! is_resource($stream)) {
            throw self::unreadable();
        }

        return $stream;
    }

    private static function unreadable(): TransientError
    {
        return new TransientError('The media file could not be read from storage. It will be tried again.');
    }
}
