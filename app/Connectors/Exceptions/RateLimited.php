<?php

namespace App\Connectors\Exceptions;

use App\Connectors\Runtime\ConnectorException;
use App\Connectors\Runtime\ErrorKind;

/**
 * The platform answered 429. `retryAfter` is what it asked for, in seconds.
 */
class RateLimited extends ConnectorException
{
    public function __construct(string $message, ?int $retryAfter = null, ?int $httpStatus = 429)
    {
        parent::__construct(ErrorKind::RateLimited, $message, 'rate_limited', $httpStatus, $retryAfter);
    }
}
