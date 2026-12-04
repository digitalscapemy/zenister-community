<?php

namespace App\Connectors\Exceptions;

use App\Connectors\Runtime\ConnectorException;
use App\Connectors\Runtime\ErrorKind;

/**
 * Zenister's developer app has used up its allowance with the platform for
 * now (YouTube's daily quota units, Google Business' requests per minute).
 * Nobody did anything wrong and nothing was posted: the engine waits
 * `retryAfter` seconds and tries again, like a rate limit, but the reason
 * `quota_exceeded` tells an administrator that the app needs a higher quota.
 */
class QuotaExceeded extends ConnectorException
{
    public function __construct(string $message, ?int $retryAfter = null, ?int $httpStatus = 403)
    {
        parent::__construct(ErrorKind::RateLimited, $message, 'quota_exceeded', $httpStatus, $retryAfter);
    }
}
