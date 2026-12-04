<?php

namespace App\Connectors\Runtime;

use RuntimeException;
use Throwable;

/**
 * Every failure a connector reports. The message is written for the person
 * using Zenister and never contains a token or a secret.
 *
 * Throw one of the subclasses in App\Connectors\Exceptions; catch this one.
 */
class ConnectorException extends RuntimeException
{
    public function __construct(
        public readonly ErrorKind $kind,
        string $message,
        /** Machine readable reason, stored as `channels.status_reason` for auth failures. */
        public readonly ?string $reason = null,
        public readonly ?int $httpStatus = null,
        /** Seconds to wait before the next attempt (rate limits). */
        public readonly ?int $retryAfter = null,
        /** The form field the message belongs to (invalid input). */
        public readonly ?string $field = null,
        ?Throwable $previous = null,
    ) {
        parent::__construct($message, 0, $previous);
    }

    public function isRetryable(): bool
    {
        return $this->kind->isRetryable();
    }
}
