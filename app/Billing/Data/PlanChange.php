<?php

namespace App\Billing\Data;

use App\Billing\Proration;
use App\Models\PlanPrice;
use Carbon\CarbonInterface;

/**
 * What moving a subscription to another price means: charged now, or
 * waiting for the period to end.
 */
final readonly class PlanChange
{
    /** Takes effect at once; the prorated difference is charged now. */
    public const UPGRADE = 'upgrade';

    /** Takes effect when the paid period ends; nothing is charged now. */
    public const DOWNGRADE = 'downgrade';

    public function __construct(
        public string $kind,
        public PlanPrice $from,
        public PlanPrice $to,
        /** When the new plan starts. */
        public CarbonInterface $effectiveAt,
        /** Upgrades only: the invoice for the difference. */
        public ?Quote $quote = null,
        public ?Proration $proration = null,
    ) {}

    public function isUpgrade(): bool
    {
        return $this->kind === self::UPGRADE;
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'kind' => $this->kind,
            'effective_at' => $this->effectiveAt->toIso8601String(),
            'quote' => $this->quote?->toArray(),
            'credit_minor' => $this->proration?->credit,
            'charge_minor' => $this->proration?->charge,
            'restarts_period' => $this->proration !== null && $this->proration->restartsPeriod,
        ];
    }
}
