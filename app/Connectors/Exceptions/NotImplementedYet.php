<?php

namespace App\Connectors\Exceptions;

use App\Connectors\Runtime\ConnectorException;
use App\Connectors\Runtime\ErrorKind;

/**
 * The connector does not do this yet. Thrown instead of pretending it worked.
 */
class NotImplementedYet extends ConnectorException
{
    public function __construct(string $platform, string $what)
    {
        parent::__construct(ErrorKind::Unsupported, "{$platform}: {$what} is not available yet.", 'not_implemented');
    }
}
