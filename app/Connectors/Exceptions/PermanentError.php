<?php

namespace App\Connectors\Exceptions;

use App\Connectors\Runtime\ConnectorException;
use App\Connectors\Runtime\ErrorKind;

/**
 * The platform refused the request and repeating it will not help
 * (content rejected, missing permission, not found).
 */
class PermanentError extends ConnectorException
{
    public function __construct(string $message, ?string $reason = 'platform_rejected', ?int $httpStatus = null)
    {
        parent::__construct(ErrorKind::Permanent, $message, $reason, $httpStatus);
    }
}
