<?php

namespace App\Connectors\Exceptions;

use App\Connectors\Runtime\ConnectorException;
use App\Connectors\Runtime\ErrorKind;
use Throwable;

/**
 * A temporary platform or network failure (5xx, timeout). Retry later; it
 * never changes a channel's status.
 */
class TransientError extends ConnectorException
{
    public function __construct(string $message, ?int $httpStatus = null, ?Throwable $previous = null)
    {
        parent::__construct(ErrorKind::Transient, $message, 'platform_unavailable', $httpStatus, previous: $previous);
    }
}
