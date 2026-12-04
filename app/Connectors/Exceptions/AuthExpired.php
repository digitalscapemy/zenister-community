<?php

namespace App\Connectors\Exceptions;

use App\Connectors\Runtime\ConnectorException;
use App\Connectors\Runtime\ErrorKind;
use Throwable;

/**
 * The platform refused the channel's credentials for good (revoked, expired
 * refresh token, bot removed). The channel becomes "needs reconnect".
 */
class AuthExpired extends ConnectorException
{
    public function __construct(string $message, string $reason = 'token_revoked', ?int $httpStatus = null, ?Throwable $previous = null)
    {
        parent::__construct(ErrorKind::Auth, $message, $reason, $httpStatus, previous: $previous);
    }
}
