<?php

namespace App\Billing;

/**
 * Money is an integer number of minor units (sen, cents) and a currency.
 * Nothing here ever holds an amount in a float.
 */
final class Money
{
    /**
     * "RM 49.00", "$49.00", "EUR 49.00".
     */
    public static function format(int $minor, string $currency): string
    {
        $currency = strtoupper($currency);
        $sign = $minor < 0 ? '-' : '';
        $absolute = abs($minor);
        $amount = number_format(intdiv($absolute, 100)).'.'.str_pad((string) ($absolute % 100), 2, '0', STR_PAD_LEFT);

        return $sign.match ($currency) {
            'MYR' => 'RM '.$amount,
            'USD' => '$'.$amount,
            default => $currency.' '.$amount,
        };
    }

    /**
     * `$amount * $numerator / $denominator`, rounded half up, in integers.
     */
    public static function ratio(int $amount, int $numerator, int $denominator): int
    {
        if ($denominator <= 0 || $amount === 0 || $numerator === 0) {
            return 0;
        }

        return intdiv($amount * $numerator * 2 + $denominator, $denominator * 2);
    }

    /**
     * A share of an amount, the share given in basis points (8% is 800).
     */
    public static function basisPoints(int $amount, int $basisPoints): int
    {
        return self::ratio($amount, $basisPoints, 10000);
    }

    /**
     * "8", "8.5" or 8.0 as basis points. Anything unreadable is 0.
     */
    public static function percentToBasisPoints(mixed $percent): int
    {
        if (! is_numeric($percent)) {
            return 0;
        }

        [$whole, $fraction] = array_pad(explode('.', trim((string) $percent), 2), 2, '');

        $basisPoints = ((int) $whole) * 100 + (int) str_pad(substr($fraction, 0, 2), 2, '0');

        return max(0, min(10000, $basisPoints));
    }

    /**
     * Basis points as a percentage for display: 800 is "8", 850 is "8.5".
     */
    public static function basisPointsToPercent(int $basisPoints): string
    {
        return rtrim(rtrim(number_format($basisPoints / 100, 2, '.', ''), '0'), '.');
    }
}
