<?php

namespace App\Mcp\OAuth;

use Illuminate\Support\Facades\Cache;
use Laravel\Passport\Passport;
use RuntimeException;

/**
 * The key pair access tokens are signed with.
 *
 * Nothing is committed and nothing has to be set up by hand: the first
 * request that needs the keys makes them, in `storage/` (ignored by git).
 * Set PASSPORT_PRIVATE_KEY and PASSPORT_PUBLIC_KEY instead when the app
 * runs on more than one machine that do not share `storage/`.
 */
final class PassportKeys
{
    public const PRIVATE_KEY = 'oauth-private.key';

    public const PUBLIC_KEY = 'oauth-public.key';

    /**
     * Make the key pair when there is none yet.
     */
    public static function ensure(int $bits = 4096): void
    {
        if (self::fromEnvironment() || self::exist()) {
            return;
        }

        // Two first requests at the same moment must not write two different pairs.
        Cache::lock('passport-keys', 30)->block(20, function () use ($bits): void {
            if (! self::exist()) {
                self::generate($bits);
            }
        });
    }

    public static function exist(): bool
    {
        return is_file(Passport::keyPath(self::PRIVATE_KEY)) && is_file(Passport::keyPath(self::PUBLIC_KEY));
    }

    private static function fromEnvironment(): bool
    {
        return (string) config('passport.private_key') !== '' && (string) config('passport.public_key') !== '';
    }

    private static function generate(int $bits): void
    {
        $key = openssl_pkey_new(['private_key_bits' => $bits, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);

        if ($key === false || ! openssl_pkey_export($key, $private)) {
            throw new RuntimeException('The OAuth signing keys could not be generated.');
        }

        $details = openssl_pkey_get_details($key);

        if ($details === false || ! is_string($details['key'] ?? null)) {
            throw new RuntimeException('The OAuth signing keys could not be generated.');
        }

        $directory = dirname(Passport::keyPath(self::PRIVATE_KEY));

        if (! is_dir($directory)) {
            mkdir($directory, 0700, true);
        }

        self::write(Passport::keyPath(self::PRIVATE_KEY), $private, 0600);
        self::write(Passport::keyPath(self::PUBLIC_KEY), $details['key'], 0660);
    }

    /**
     * Written under another name first, so a reader never sees half a key.
     */
    private static function write(string $path, string $contents, int $mode): void
    {
        // Ends in ".key" so git ignores it too if a crash leaves it behind.
        $temporary = dirname($path).DIRECTORY_SEPARATOR.'tmp-'.bin2hex(random_bytes(6)).'.key';

        if (file_put_contents($temporary, $contents) === false) {
            throw new RuntimeException('The OAuth signing keys could not be written to storage.');
        }

        @chmod($temporary, $mode);

        if (! rename($temporary, $path)) {
            @unlink($temporary);

            throw new RuntimeException('The OAuth signing keys could not be written to storage.');
        }
    }
}
