<?php

namespace App\Connectors\Exceptions;

use App\Connectors\Runtime\ConnectorException;
use App\Connectors\Runtime\ErrorKind;

/**
 * The platform is switched off (or not set up) in /admin. Nothing can be
 * connected to it, and posts for its channels are held.
 */
class ConnectorDisabled extends ConnectorException
{
    public function __construct(string $name)
    {
        parent::__construct(ErrorKind::Unsupported, "{$name} is not available right now.", 'connector_disabled');
    }
}
