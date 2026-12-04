<?php

namespace App\Api;

use Carbon\CarbonImmutable;
use DateTimeImmutable;
use DateTimeInterface;
use Throwable;

/**
 * Times in the public API (docs/API.md section 1.5): out as ISO-8601 in
 * UTC with whole seconds and a `Z`; in only with a `Z` or an offset, never
 * guessed.
 */
final class ApiTime
{
    private const WITH_ZONE = '/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}(:\d{2}(\.\d{1,6})?)?(Z|[+-]\d{2}:\d{2})$/i';

    public static function format(?DateTimeInterface $time): ?string
    {
        return $time === null ? null : CarbonImmutable::instance($time)->utc()->format('Y-m-d\TH:i:s\Z');
    }

    /**
     * Re-format a time another presenter wrote as ISO-8601.
     */
    public static function fromIso(mixed $time): ?string
    {
        if (! is_string($time) || $time === '') {
            return null;
        }

        try {
            return self::format(new DateTimeImmutable($time));
        } catch (Throwable) {
            return null;
        }
    }

    /**
     * Read a time a client sent. Null when it has no zone or is not a time.
     */
    public static function parse(mixed $value): ?CarbonImmutable
    {
        if (! is_string($value) || preg_match(self::WITH_ZONE, $value) !== 1) {
            return null;
        }

        try {
            return CarbonImmutable::instance(new DateTimeImmutable($value))->utc();
        } catch (Throwable) {
            return null;
        }
    }
}
