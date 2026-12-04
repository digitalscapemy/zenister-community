<?php

namespace App\Posts;

use Carbon\CarbonImmutable;

/**
 * The engine's numbers (config/publishing.php) and the retry schedule.
 * See docs/ARCHITECTURE.md section 5.5.
 */
final class PublishingPolicy
{
    public static function queue(): string
    {
        return (string) config('publishing.queue', 'default');
    }

    /**
     * The queue a publish job for this platform goes on: `publish-facebook`,
     * `publish-threads` and so on, so a slow or rate-limited platform never
     * holds up the others and each can be given workers of its own. With
     * per-platform queues switched off, or no platform known, it is queue().
     */
    public static function queueFor(?string $platform): string
    {
        if ($platform === null || $platform === '' || ! (bool) config('publishing.queue_per_platform', true)) {
            return self::queue();
        }

        return (string) config('publishing.platform_queue_prefix', 'publish-').$platform;
    }

    /**
     * Every queue a general worker has to listen on, publishing first:
     * one per platform, then the shared queues (media, webhooks, insights,
     * default). `php artisan publishing:queues` prints it for the worker's
     * --queue option, so a new platform never needs the worker changed.
     *
     * @param  list<string>  $platforms
     * @return list<string>
     */
    public static function workerQueues(array $platforms): array
    {
        $perPlatform = array_map(self::queueFor(...), $platforms);

        return array_values(array_unique(array_filter([
            ...$perPlatform,
            self::queue(),
            (string) config('media.queue', 'media'),
            (string) config('webhooks.queue', 'default'),
            (string) config('insights.queue', 'default'),
            'default',
        ], fn (string $queue) => $queue !== '')));
    }

    public static function leaseSeconds(): int
    {
        return max(10, (int) config('publishing.lease_seconds', 120));
    }

    public static function leaseExpiry(): CarbonImmutable
    {
        return CarbonImmutable::now()->addSeconds(self::leaseSeconds());
    }

    public static function claimBatch(): int
    {
        return max(1, (int) config('publishing.claim_batch', 500));
    }

    public static function maxAttempts(): int
    {
        return max(1, (int) config('publishing.max_attempts', 5));
    }

    public static function internalMaxAttempts(): int
    {
        return max(1, (int) config('publishing.internal_max_attempts', 2));
    }

    /**
     * Seconds to wait after the given failed attempt (1 = the first),
     * without jitter: 1 min, 5 min, 15 min, 1 hour.
     */
    public static function backoff(int $attempt): int
    {
        /** @var list<int> $steps */
        $steps = array_values((array) config('publishing.backoff', [60, 300, 900, 3600]));

        return (int) ($steps[min(max($attempt, 1), count($steps)) - 1] ?? 60);
    }

    /**
     * When to try again after the given failed attempt, with jitter.
     */
    public static function nextAttemptAt(int $attempt): CarbonImmutable
    {
        $base = self::backoff($attempt);
        $spread = (int) round($base * max(0.0, (float) config('publishing.jitter', 0.1)));

        return CarbonImmutable::now()->addSeconds($base + ($spread > 0 ? random_int(-$spread, $spread) : 0));
    }

    public static function rateLimitWait(?int $retryAfter): int
    {
        $wait = $retryAfter ?? (int) config('publishing.rate_limit_default_wait', 300);

        return min(max(1, $wait), self::rateLimitMaxWait());
    }

    public static function rateLimitMaxWait(): int
    {
        return max(60, (int) config('publishing.rate_limit_max_wait', 86400));
    }

    public static function appCredentialsRecheck(): int
    {
        return max(60, (int) config('publishing.app_credentials_recheck', 900));
    }

    /**
     * How often one publish may start over from an earlier step because a
     * platform lost an upload session (counted since the last failure).
     */
    public static function maxPlanRestarts(): int
    {
        return max(0, (int) config('publishing.max_plan_restarts', 2));
    }

    /**
     * Seconds before a restarted plan runs again.
     */
    public static function planRestartDelay(): int
    {
        return max(0, (int) config('publishing.plan_restart_delay', 5));
    }

    /**
     * How long a platform may process media before the target fails: the
     * platform's own number when it has one, else the general one.
     */
    public static function maxProcessingWait(?string $platform = null): int
    {
        $own = $platform === null ? null : config("publishing.processing_wait.{$platform}");

        return max(60, (int) ($own ?? config('publishing.max_processing_wait', 1800)));
    }

    /**
     * Seconds until a step that answered "not ready yet" is asked again.
     *
     * The connector's number is how often to look once the platform is slow
     * (`$hint`). Most waits end within seconds (a Threads text container,
     * an Instagram image), so the first ones are shorter: at most `fast`
     * seconds while the wait is young, at most `medium` for the next minutes,
     * then the connector's own number. Never longer than `$hint`, so an
     * upload that yields with wait(1) keeps going at once.
     */
    public static function pollDelay(int $hint, int $waitedSeconds): int
    {
        $hint = max(1, $hint);
        $poll = (array) config('publishing.poll', []);

        $cap = match (true) {
            $waitedSeconds < (int) ($poll['fast_for'] ?? 20) => (int) ($poll['fast'] ?? 2),
            $waitedSeconds < (int) ($poll['medium_for'] ?? 120) => (int) ($poll['medium'] ?? 5),
            default => $hint,
        };

        return max(1, min($hint, $cap));
    }

    /**
     * Whether a short wait is spent in the running job instead of going back
     * to the queue: only for waits of a few seconds, and only while the job
     * is young, so it stays far below the job's timeout.
     */
    public static function pollsInline(int $delay, int $runSeconds): bool
    {
        $poll = (array) config('publishing.poll', []);

        return $delay <= (int) ($poll['inline_max_delay'] ?? 3)
            && $runSeconds + $delay <= (int) ($poll['inline_budget'] ?? 20);
    }

    /**
     * After this many seconds a run starts no further step: it goes back to
     * the queue and carries on in a fresh job (a long chain of upload slices
     * would otherwise run into the job's timeout).
     */
    public static function runBudget(): int
    {
        return max(10, (int) config('publishing.poll.run_budget', 40));
    }

    /**
     * How long the per-channel publish lock lasts when nobody lets go of it.
     */
    public static function channelLockSeconds(): int
    {
        return max(30, (int) config('publishing.channel_lock.seconds', 120));
    }

    /**
     * When a target that found its channel busy looks again by itself.
     */
    public static function channelLockRetry(): int
    {
        return max(1, (int) config('publishing.channel_lock.retry_seconds', 60));
    }

    /**
     * Whether gaps and caps are applied at all.
     */
    public static function pacing(): bool
    {
        return (bool) config('publishing.pacing', true);
    }

    /**
     * Seconds between two posts going out on one channel of a platform.
     */
    public static function minGap(string $platform): int
    {
        if (! self::pacing()) {
            return 0;
        }

        return max(0, (int) (config("publishing.min_gap.platforms.{$platform}") ?? config('publishing.min_gap.default', 0)));
    }

    /**
     * The most posts one channel of a platform publishes in an hour and in
     * a day. Null = no cap.
     *
     * @return array{hour: int|null, day: int|null}
     */
    public static function caps(string $platform): array
    {
        if (! self::pacing()) {
            return ['hour' => null, 'day' => null];
        }

        $default = (array) config('publishing.caps.default', []);
        $own = (array) config("publishing.caps.platforms.{$platform}", []);
        $caps = [];

        foreach (['hour', 'day'] as $window) {
            $value = array_key_exists($window, $own) ? $own[$window] : ($default[$window] ?? null);
            $caps[$window] = $value === null ? null : max(0, (int) $value);
        }

        return $caps;
    }
}
