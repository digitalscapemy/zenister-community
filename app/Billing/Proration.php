<?php

namespace App\Billing;

use DateTimeInterface;

/**
 * What a plan change in the middle of a paid period costs, to the second.
 *
 *     credit = what was paid for the period  x  unused share of the period
 *     charge = the new price                 x  unused share of the period
 *     due    = charge - credit
 *
 * When the billing interval changes too (monthly to yearly), the period
 * cannot be kept: a new one starts now, so the charge is the whole new price.
 *
 * All amounts are before tax, in minor units. Rounding is half up.
 */
final readonly class Proration
{
    private function __construct(
        /** Unused value of the current plan, given back. */
        public int $credit,
        /** What the new plan costs for the time it will be used. */
        public int $charge,
        /** Seconds left in the period at the moment of the change. */
        public int $remaining,
        /** Length of the period in seconds. */
        public int $total,
        /** Whether a new billing period starts at the moment of the change. */
        public bool $restartsPeriod,
    ) {}

    /**
     * @param  int  $paid  What was paid for the current period, before tax.
     * @param  int  $newPrice  The full price of the new plan for one of its periods, before tax.
     */
    public static function between(
        int $paid,
        int $newPrice,
        DateTimeInterface $periodStart,
        DateTimeInterface $periodEnd,
        DateTimeInterface $at,
        bool $sameInterval = true,
    ): self {
        $total = max(0, $periodEnd->getTimestamp() - $periodStart->getTimestamp());
        $remaining = max(0, min($total, $periodEnd->getTimestamp() - $at->getTimestamp()));

        $credit = Money::ratio(max(0, $paid), $remaining, $total);
        $charge = $sameInterval ? Money::ratio(max(0, $newPrice), $remaining, $total) : max(0, $newPrice);

        return new self($credit, $charge, $remaining, $total, ! $sameInterval);
    }

    /**
     * What is owed now, before discounts and tax. Negative when the unused
     * credit is worth more than the new charge.
     */
    public function due(): int
    {
        return $this->charge - $this->credit;
    }
}
