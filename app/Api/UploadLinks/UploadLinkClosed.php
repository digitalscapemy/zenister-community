<?php

namespace App\Api\UploadLinks;

use RuntimeException;

/**
 * An upload link that takes nothing (more): it is not known, ran out, was
 * used up, or whoever made it may no longer upload. An expected outcome.
 */
class UploadLinkClosed extends RuntimeException
{
    public const NOT_FOUND = 'not_found';

    public const EXPIRED = 'expired';

    public const COMPLETED = 'completed';

    public const REVOKED = 'revoked';

    public function __construct(public readonly string $reason)
    {
        parent::__construct(match ($reason) {
            self::EXPIRED => 'This upload link has expired. Ask for a new one.',
            self::COMPLETED => 'This upload link has been used. Ask for a new one to add more files.',
            self::REVOKED => 'This upload link no longer works. Ask for a new one.',
            default => 'This upload link does not exist.',
        });
    }

    /**
     * Expected outcome; keep it out of the logs.
     */
    public function report(): void
    {
        //
    }
}
