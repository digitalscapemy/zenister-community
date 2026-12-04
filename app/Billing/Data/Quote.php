<?php

namespace App\Billing\Data;

use App\Billing\Money;
use App\Billing\Tax;
use App\Models\Coupon;

/**
 * The sums of one invoice before it exists: lines, discount, tax, total.
 * Everything is minor units of `currency`.
 *
 *     subtotal  = sum of the lines
 *     discount  = what the coupon takes off the subtotal
 *     tax       = on (subtotal - discount)
 *     total     = subtotal - discount (+ tax, unless prices include it)
 */
final readonly class Quote
{
    /**
     * @param  list<array{description: string, amount_minor: int}>  $lines
     * @param  int  $taxRate  Basis points.
     */
    public function __construct(
        public string $currency,
        public array $lines,
        public int $subtotal,
        public int $discount,
        public int $tax,
        public int $total,
        public int $taxRate,
        public bool $taxInclusive,
        public ?Coupon $coupon = null,
    ) {}

    /**
     * Price a list of lines.
     *
     * @param  list<array{description: string, amount_minor: int}>  $lines
     * @param  int|null  $discountBase  What the coupon applies to; the subtotal when null.
     */
    public static function make(
        string $currency,
        array $lines,
        ?Coupon $coupon = null,
        int $taxRate = 0,
        bool $taxInclusive = false,
        ?int $discountBase = null,
    ): self {
        $subtotal = array_sum(array_column($lines, 'amount_minor'));
        $discount = $coupon === null ? 0 : min(max(0, $subtotal), $coupon->discountOn($discountBase ?? $subtotal));
        $taxed = Tax::on(max(0, $subtotal - $discount), $taxRate, $taxInclusive);

        return new self(strtoupper($currency), $lines, $subtotal, $discount, $taxed['tax'], $taxed['total'], $taxRate, $taxInclusive, $discount > 0 ? $coupon : null);
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'currency' => $this->currency,
            'lines' => $this->lines,
            'subtotal_minor' => $this->subtotal,
            'discount_minor' => $this->discount,
            'tax_minor' => $this->tax,
            'total_minor' => $this->total,
            'tax_rate' => Money::basisPointsToPercent($this->taxRate),
            'tax_inclusive' => $this->taxInclusive,
            'coupon' => $this->coupon === null ? null : ['code' => $this->coupon->code, 'summary' => $this->coupon->describe()],
        ];
    }
}
