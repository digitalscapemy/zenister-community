<?php

namespace App\Billing\Gateways;

/**
 * Stripe's webhook signature, checked by hand.
 *
 * Header: `Stripe-Signature: t=<unix seconds>,v1=<hex>[,v1=<hex>...]`.
 * Each v1 is HMAC-SHA256 over "<t>.<raw body>" with the endpoint's signing
 * secret (whsec_...). Several v1 values appear while a secret is rolled;
 * one match is enough. A timestamp too far from now is refused, so a
 * captured request cannot be replayed later.
 */
final class StripeSignature
{
    public static function sign(string $body, int $timestamp, string $secret): string
    {
        return hash_hmac('sha256', $timestamp.'.'.$body, $secret);
    }

    /**
     * The header value for a body, as Stripe would send it.
     */
    public static function header(string $body, string $secret, ?int $timestamp = null): string
    {
        $timestamp ??= time();

        return "t={$timestamp},v1=".self::sign($body, $timestamp, $secret);
    }

    public static function isValid(string $body, string $header, string $secret, int $tolerance = 300, ?int $now = null): bool
    {
        if ($secret === '' || $header === '') {
            return false;
        }

        $timestamp = null;
        $signatures = [];

        foreach (explode(',', $header) as $part) {
            [$name, $value] = array_pad(explode('=', trim($part), 2), 2, '');

            if ($name === 't' && ctype_digit($value)) {
                $timestamp = (int) $value;
            } elseif ($name === 'v1' && $value !== '') {
                $signatures[] = $value;
            }
        }

        if ($timestamp === null || $signatures === []) {
            return false;
        }

        if (abs(($now ?? time()) - $timestamp) > $tolerance) {
            return false;
        }

        $expected = self::sign($body, $timestamp, $secret);

        foreach ($signatures as $signature) {
            if (hash_equals($expected, $signature)) {
                return true;
            }
        }

        return false;
    }
}
