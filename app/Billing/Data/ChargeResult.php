<?php

namespace App\Billing\Data;

/**
 * The answer to charging a saved payment method with nobody present.
 */
final readonly class ChargeResult
{
    public const SUCCEEDED = 'succeeded';

    public const FAILED = 'failed';

    /** Accepted, outcome not known yet: a webhook will tell. */
    public const PENDING = 'pending';

    /**
     * @param  string|null  $paymentId  The gateway's id for the attempt, when it got that far.
     * @param  GatewayEvent|null  $event  A success, in the same shape a webhook delivers it.
     */
    public function __construct(
        public string $status,
        public ?string $paymentId = null,
        public ?GatewayEvent $event = null,
        public ?string $failureCode = null,
        public ?string $failureMessage = null,
    ) {}

    public function succeeded(): bool
    {
        return $this->status === self::SUCCEEDED;
    }

    public function failed(): bool
    {
        return $this->status === self::FAILED;
    }
}
