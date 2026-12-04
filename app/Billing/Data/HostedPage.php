<?php

namespace App\Billing\Data;

/**
 * A page at the gateway the customer is sent to.
 */
final readonly class HostedPage
{
    /**
     * @param  string|null  $reference  The gateway's id for the visit (Stripe session, CHIP purchase);
     *                                  null when the gateway does not report back about it.
     */
    public function __construct(
        public string $url,
        public ?string $reference = null,
    ) {}
}
