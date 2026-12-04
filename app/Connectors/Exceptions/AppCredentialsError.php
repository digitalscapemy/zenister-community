<?php

namespace App\Connectors\Exceptions;

use App\Connectors\Runtime\ConnectorException;
use App\Connectors\Runtime\ErrorKind;

/**
 * Zenister's own developer app or shared bot was refused (wrong client
 * secret, revoked bot token). A superadmin has to fix it in /admin; the
 * channels that use the app are NOT marked as needing a reconnect.
 */
class AppCredentialsError extends ConnectorException
{
    public function __construct(string $message, ?int $httpStatus = null)
    {
        parent::__construct(ErrorKind::AppCredentials, $message, 'app_credentials', $httpStatus);
    }
}
