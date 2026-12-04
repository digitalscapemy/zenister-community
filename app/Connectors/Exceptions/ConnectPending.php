<?php

namespace App\Connectors\Exceptions;

use App\Connectors\Runtime\ConnectorException;
use App\Connectors\Runtime\ErrorKind;

/**
 * A connect flow is still waiting for the person: the one-time code has not
 * been seen yet. Not a failure; ask again in a moment.
 */
class ConnectPending extends ConnectorException
{
    public function __construct(string $message)
    {
        parent::__construct(ErrorKind::Pending, $message, 'pending');
    }
}
