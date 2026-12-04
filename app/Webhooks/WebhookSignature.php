<?php

namespace App\Webhooks;

use InvalidArgumentException;

/**
 * Signing as in the Standard Webhooks specification (docs/API.md section
 * 5.4): HMAC-SHA256 over `{id}.{timestamp}.{raw body}`, keyed with the
 * bytes behind the base64 part of a `whsec_` secret, sent as `v1,<base64>`.
 */
final class WebhookSignature
{
    public const PREFIX = 'whsec_';

    /** Bytes of key material in a new secret. */
    private const KEY_BYTES = 24;

    /**
     * A new secret: `whsec_` and 24 random bytes in base64.
     */
    public static function newSecret(): string
    {
        return self::PREFIX.base64_encode(random_bytes(self::KEY_BYTES));
    }

    /**
     * One signature, `v1,<base64>`.
     *
     * @throws InvalidArgumentException when the secret is not a `whsec_` secret.
     */
    public static function sign(string $secret, string $id, int $timestamp, string $body): string
    {
        $key = str_starts_with($secret, self::PREFIX)
            ? base64_decode(substr($secret, strlen(self::PREFIX)), true)
            : false;

        if ($key === false || $key === '') {
            throw new InvalidArgumentException('Not a webhook secret.');
        }

        return 'v1,'.base64_encode(hash_hmac('sha256', "{$id}.{$timestamp}.{$body}", $key, true));
    }

    /**
     * The three headers of a delivery. With more than one secret (while
     * one is being rotated out) `webhook-signature` carries a signature for
     * each, separated by a space.
     *
     * @param  list<string>  $secrets
     * @return array{webhook-id: string, webhook-timestamp: string, webhook-signature: string}
     */
    public static function headers(array $secrets, string $id, int $timestamp, string $body): array
    {
        return [
            'webhook-id' => $id,
            'webhook-timestamp' => (string) $timestamp,
            'webhook-signature' => implode(' ', array_map(
                fn (string $secret) => self::sign($secret, $id, $timestamp, $body),
                $secrets,
            )),
        ];
    }

    /**
     * Whether a `webhook-signature` header holds a valid signature for the
     * secret. What a receiver does; here for tests and for checking our own work.
     */
    public static function verify(string $secret, string $id, int $timestamp, string $body, string $header): bool
    {
        $expected = self::sign($secret, $id, $timestamp, $body);

        foreach (explode(' ', $header) as $candidate) {
            if (hash_equals($expected, $candidate)) {
                return true;
            }
        }

        return false;
    }
}
