<?php

namespace App\Api;

/**
 * The IDs the public API shows: a prefix that names the kind of object and
 * the record's own ID in lowercase base32 (docs/API.md section 1.4), e.g.
 * `post_01jdqk2m8v…`. Clients treat them as opaque strings.
 *
 * A UUID becomes 26 characters. Workspaces and members have numeric IDs
 * inside Zenister; those become a short base32 number.
 */
final class PublicId
{
    public const WORKSPACE = 'ws';

    public const MEMBER = 'mem';

    public const INVITE = 'inv';

    public const API_KEY = 'key';

    public const CHANNEL = 'ch';

    public const MEDIA = 'med';

    public const UPLOAD_LINK = 'upl';

    public const POST = 'post';

    public const POST_TARGET = 'pt';

    public const BATCH = 'bat';

    public const SERIES = 'ser';

    public const THREAD = 'thr';

    /** Messages and internal notes of a conversation: one stream, one prefix. */
    public const MESSAGE = 'msg';

    public const SAVED_REPLY = 'rep';

    public const FLOW = 'flow';

    public const FLOW_RUN = 'run';

    public const SOURCE = 'src';

    public const WEBHOOK = 'wh';

    public const DELIVERY = 'dlv';

    public const REQUEST = 'req';

    /** Crockford's alphabet, lowercase: no i, l, o or u. */
    private const ALPHABET = '0123456789abcdefghjkmnpqrstvwxyz';

    public static function encode(string $prefix, string|int|null $id): ?string
    {
        if ($id === null) {
            return null;
        }

        return $prefix.'_'.(is_int($id) ? self::fromInt($id) : self::fromUuid($id));
    }

    /**
     * The UUID behind a public ID, or null when it is not one of this kind.
     */
    public static function uuid(string $prefix, mixed $value): ?string
    {
        $body = self::body($prefix, $value);

        if ($body === null || strlen($body) !== 26) {
            return null;
        }

        $bits = '';

        foreach (str_split($body) as $char) {
            $bits .= str_pad(decbin((int) strpos(self::ALPHABET, $char)), 5, '0', STR_PAD_LEFT);
        }

        // 26 characters hold 130 bits; a UUID has 128.
        if (! str_starts_with($bits, '00')) {
            return null;
        }

        $hex = '';

        foreach (str_split(substr($bits, 2), 4) as $nibble) {
            $hex .= dechex((int) bindec($nibble));
        }

        return sprintf('%s-%s-%s-%s-%s', substr($hex, 0, 8), substr($hex, 8, 4), substr($hex, 12, 4), substr($hex, 16, 4), substr($hex, 20, 12));
    }

    /**
     * The numeric ID behind a public ID, or null when it is not one of this kind.
     */
    public static function int(string $prefix, mixed $value): ?int
    {
        $body = self::body($prefix, $value);

        if ($body === null || strlen($body) > 12) {
            return null;
        }

        $number = 0;

        foreach (str_split($body) as $char) {
            $number = $number * 32 + (int) strpos(self::ALPHABET, $char);
        }

        return $number;
    }

    private static function body(string $prefix, mixed $value): ?string
    {
        if (! is_string($value) || ! str_starts_with($value, $prefix.'_')) {
            return null;
        }

        $body = substr($value, strlen($prefix) + 1);

        return $body !== '' && strspn($body, self::ALPHABET) === strlen($body) ? $body : null;
    }

    private static function fromUuid(string $uuid): string
    {
        $bits = '00';

        foreach (str_split(str_replace('-', '', strtolower($uuid))) as $char) {
            $bits .= str_pad(decbin((int) hexdec($char)), 4, '0', STR_PAD_LEFT);
        }

        $encoded = '';

        foreach (str_split($bits, 5) as $chunk) {
            $encoded .= self::ALPHABET[(int) bindec($chunk)];
        }

        return $encoded;
    }

    private static function fromInt(int $number): string
    {
        $encoded = '';

        do {
            $encoded = self::ALPHABET[$number % 32].$encoded;
            $number = intdiv($number, 32);
        } while ($number > 0);

        return $encoded;
    }
}
