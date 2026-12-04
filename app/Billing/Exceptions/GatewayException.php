<?php

namespace App\Billing\Exceptions;

use RuntimeException;

/**
 * A gateway refused a request or could not be reached. The message is the
 * gateway's own error text and code: never a key, and never request data.
 */
class GatewayException extends RuntimeException
{
    public function __construct(
        public readonly string $gateway,
        string $message,
        public readonly int $status = 0,
        public readonly ?string $errorCode = null,
        /** The decline reason, when the gateway refused to take a payment. */
        public readonly ?string $declineCode = null,
    ) {
        parent::__construct($message);
    }

    /**
     * Whether the gateway turned down the payment itself (a declined card),
     * as opposed to the request being wrong or the gateway being down.
     */
    public function isDecline(): bool
    {
        return $this->status === 402 || $this->declineCode !== null;
    }
}
