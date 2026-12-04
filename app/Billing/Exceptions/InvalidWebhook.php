<?php

namespace App\Billing\Exceptions;

use RuntimeException;

/**
 * An incoming webhook that cannot be trusted or read: no signing key set,
 * a bad or stale signature, a body that is not what the gateway sends.
 */
class InvalidWebhook extends RuntimeException
{
    public function __construct(string $message, public readonly int $status = 400)
    {
        parent::__construct($message);
    }

    public static function notConfigured(string $gateway): self
    {
        return new self("The {$gateway} webhook signing key is not configured.", 503);
    }

    public static function badSignature(): self
    {
        return new self('Invalid signature.', 401);
    }

    public static function malformed(): self
    {
        return new self('Malformed payload.', 400);
    }
}
