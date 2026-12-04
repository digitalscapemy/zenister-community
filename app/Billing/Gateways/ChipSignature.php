<?php

namespace App\Billing\Gateways;

/**
 * CHIP's webhook and callback signature, checked by hand.
 *
 * Header: `X-Signature: <base64>`. The value is an RSA PKCS#1 v1.5 signature
 * over the SHA-256 digest of the raw request body, made with CHIP's private
 * key. It is checked with a public key in PEM form: the one shown when a
 * webhook is created in the CHIP dashboard, or, for the `success_callback`
 * of a purchase, the company key from `GET /public_key/`.
 */
final class ChipSignature
{
    public static function isValid(string $body, string $signature, string $publicKey): bool
    {
        $signature = trim($signature);

        if ($signature === '' || trim($publicKey) === '') {
            return false;
        }

        $decoded = base64_decode($signature, true);

        if ($decoded === false || $decoded === '') {
            return false;
        }

        $key = openssl_pkey_get_public(self::pem($publicKey));

        if ($key === false) {
            // Not a key: drop what OpenSSL queued so it does not surface elsewhere.
            while (openssl_error_string() !== false);

            return false;
        }

        return openssl_verify($body, $decoded, $key, OPENSSL_ALGO_SHA256) === 1;
    }

    /**
     * A key pasted into a one-line field loses its line breaks; put them back.
     */
    public static function pem(string $key): string
    {
        $key = trim(str_replace(['\n', "\r"], ["\n", ''], $key));

        if (! str_contains($key, "\n") && preg_match('/^(-----BEGIN [A-Z ]+-----)\s*(.+?)\s*(-----END [A-Z ]+-----)$/s', $key, $parts) === 1) {
            $key = $parts[1]."\n".chunk_split(preg_replace('/\s+/', '', $parts[2]) ?? '', 64, "\n").$parts[3];
        }

        return $key;
    }
}
