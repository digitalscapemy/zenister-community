<?php

namespace App\Webhooks;

use Carbon\CarbonImmutable;

/**
 * The numbers of docs/API.md section 5.5, read from config/webhooks.php.
 */
final class DeliveryPolicy
{
    public static function queue(): string
    {
        return (string) config('webhooks.queue', 'default');
    }

    public static function maxEndpoints(): int
    {
        return (int) config('webhooks.max_endpoints', 20);
    }

    public static function maxAttempts(): int
    {
        return (int) config('webhooks.max_attempts', 8);
    }

    public static function timeout(): int
    {
        return (int) config('webhooks.timeout', 10);
    }

    public static function connectTimeout(): int
    {
        return (int) config('webhooks.connect_timeout', 5);
    }

    public static function leaseSeconds(): int
    {
        return (int) config('webhooks.lease_seconds', 60);
    }

    public static function retentionDays(): int
    {
        return (int) config('webhooks.retention_days', 30);
    }

    public static function excerptBytes(): int
    {
        return (int) config('webhooks.response_excerpt_bytes', 1024);
    }

    public static function disableAfterDays(): int
    {
        return (int) config('webhooks.disable_after_days', 5);
    }

    public static function disableAfterExhausted(): int
    {
        return (int) config('webhooks.disable_after_exhausted', 10);
    }

    public static function warnAfterDays(): int
    {
        return (int) config('webhooks.warn_after_days', 2);
    }

    /**
     * Seconds to wait after attempt number `$attempts` failed, without
     * jitter. Null when that was the last attempt.
     */
    public static function backoff(int $attempts): ?int
    {
        if ($attempts >= self::maxAttempts()) {
            return null;
        }

        /** @var list<int> $schedule */
        $schedule = (array) config('webhooks.backoff', [30, 120, 600, 3600, 14400, 43200, 86400]);

        return (int) ($schedule[$attempts - 1] ?? end($schedule) ?: 86400);
    }

    /**
     * When the next attempt is due after attempt number `$attempts`
     * failed, or null when there is none. The schedule's wait is made
     * longer by up to 10%; a `Retry-After` the endpoint sent is followed
     * when it is longer than that, up to an hour.
     */
    public static function nextAttemptAt(int $attempts, ?int $retryAfter = null): ?CarbonImmutable
    {
        $wait = self::backoff($attempts);

        if ($wait === null) {
            return null;
        }

        $jitter = (float) config('webhooks.jitter', 0.1);

        if ($jitter > 0) {
            $wait += (int) round($wait * $jitter * (random_int(0, 1000) / 1000));
        }

        if ($retryAfter !== null) {
            $wait = max($wait, min($retryAfter, (int) config('webhooks.retry_after_max', 3600)));
        }

        return CarbonImmutable::now()->addSeconds($wait);
    }
}
