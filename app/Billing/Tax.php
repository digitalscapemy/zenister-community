<?php

namespace App\Billing;

use App\Models\BillingCustomer;

/**
 * Sales tax, kept simple: one rate (SST) from /admin, charged to customers
 * billed in the home country. When a workspace has not said where it is, a
 * price in the home currency counts as local.
 */
class Tax
{
    /**
     * The configured rate in basis points: 8% is 800.
     */
    public function rate(): int
    {
        return Money::percentToBasisPoints(config('billing.tax.rate'));
    }

    public function label(): string
    {
        return (string) (config('billing.tax.label') ?: 'Tax');
    }

    /**
     * The rate that applies to an invoice for this customer, in basis points.
     */
    public function rateFor(?BillingCustomer $customer, string $currency): int
    {
        $rate = $this->rate();

        if ($rate === 0) {
            return 0;
        }

        $home = strtoupper((string) config('billing.tax.country', 'MY'));
        $country = $customer?->country;

        if (filled($country)) {
            return strtoupper((string) $country) === $home ? $rate : 0;
        }

        return strtoupper($currency) === 'MYR' ? $rate : 0;
    }

    /**
     * Work out the tax on an amount.
     *
     * @return array{tax: int, total: int}
     */
    public static function on(int $amount, int $rate, bool $inclusive): array
    {
        if ($amount <= 0 || $rate <= 0) {
            return ['tax' => 0, 'total' => max(0, $amount)];
        }

        if ($inclusive) {
            // The amount already contains the tax: take it back out.
            return ['tax' => $amount - Money::ratio($amount, 10000, 10000 + $rate), 'total' => $amount];
        }

        $tax = Money::basisPoints($amount, $rate);

        return ['tax' => $tax, 'total' => $amount + $tax];
    }
}
