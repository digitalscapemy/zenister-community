<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpFoundation\Response;

/**
 * Verifies the signature of an incoming Sendscape webhook.
 *
 * Scheme (https://sendscape.ai/docs/webhooks): `Sendscape-Signature: v1=<hex>` where the digest is
 * HMAC-SHA256 over "{Sendscape-Timestamp}.{raw body}" with the endpoint secret; the timestamp is
 * Unix seconds and must be within 5 minutes of now.
 */
class VerifySendscapeSignature
{
    public const TOLERANCE_SECONDS = 300;

    public function handle(Request $request, Closure $next): Response
    {
        $secret = config('services.sendscape.webhook_secret');

        if (! is_string($secret) || $secret === '') {
            Log::error('Sendscape webhook received but SENDSCAPE_WEBHOOK_SECRET is not set.');

            abort(503, 'Webhook secret is not configured.');
        }

        $timestamp = (string) $request->header('Sendscape-Timestamp', '');
        $signature = (string) $request->header('Sendscape-Signature', '');

        if (! self::isValid($request->getContent(), $timestamp, $signature, $secret)) {
            abort(401, 'Invalid signature.');
        }

        return $next($request);
    }

    public static function sign(string $body, string $timestamp, string $secret): string
    {
        return 'v1='.hash_hmac('sha256', $timestamp.'.'.$body, $secret);
    }

    public static function isValid(string $body, string $timestamp, string $signature, string $secret): bool
    {
        if ($signature === '' || ! ctype_digit($timestamp)) {
            return false;
        }

        if (abs(time() - (int) $timestamp) > self::TOLERANCE_SECONDS) {
            return false;
        }

        return hash_equals(self::sign($body, $timestamp, $secret), $signature);
    }
}
