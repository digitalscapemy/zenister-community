<?php

namespace App\Connectors\Exceptions;

use App\Connectors\Runtime\ConnectorException;
use App\Connectors\Runtime\ErrorKind;
use Throwable;

/**
 * What the person typed or did is wrong: a bad handle, a wrong password, an
 * address Zenister will not call, a permission they did not grant. Shown
 * next to `field` in the connect form.
 */
class InvalidInput extends ConnectorException
{
    public function __construct(string $message, ?string $field = null, ?string $reason = 'invalid_input', ?Throwable $previous = null)
    {
        parent::__construct(ErrorKind::InvalidInput, $message, $reason, field: $field, previous: $previous);
    }
}
