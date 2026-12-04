<?php

namespace App\Media;

use RuntimeException;

/**
 * An uploaded file turned out to be unusable. The code is stored in
 * `media.error_code` and shown to the person with `message()`.
 */
class MediaFailure extends RuntimeException
{
    public const UNSUPPORTED_FORMAT = 'unsupported_format';

    public const CORRUPT_FILE = 'corrupt_file';

    public const TOO_LARGE = 'too_large';

    public const STORAGE_FULL = 'storage_full';

    public const PROCESSING_FAILED = 'processing_failed';

    /** The container is a video file but holds no picture track (audio only). */
    public const NO_VIDEO_STREAM = 'no_video_stream';

    public function __construct(public readonly string $errorCode)
    {
        parent::__construct(self::message($errorCode));
    }

    /**
     * What to tell the person, in plain words.
     */
    public static function message(string $code): string
    {
        return match ($code) {
            self::UNSUPPORTED_FORMAT => 'This file type is not supported. Upload a JPEG, PNG, WebP or GIF image, an MP4, MOV or WebM video, or a PDF.',
            self::CORRUPT_FILE => 'This file could not be read. It may be damaged.',
            self::TOO_LARGE => 'This file is too large.',
            self::NO_VIDEO_STREAM => 'This file has sound but no picture. Upload a video file.',
            self::STORAGE_FULL => 'Your workspace is out of media storage.',
            default => 'This file could not be processed. Try again.',
        };
    }
}
