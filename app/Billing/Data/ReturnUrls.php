<?php

namespace App\Billing\Data;

/**
 * Where a gateway sends the customer back to, and where it calls us.
 */
final readonly class ReturnUrls
{
    public function __construct(
        public string $success,
        public string $cancel,
        /** Server-to-server callback (CHIP). Null: the gateway's account-wide webhook is used. */
        public ?string $callback = null,
    ) {}
}
