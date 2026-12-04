<?php

namespace App\Connectors\Runtime;

/**
 * The outcome of running one step. A failure is an exception, never a result.
 */
final readonly class StepResult
{
    public const DONE = 'done';

    public const WAIT = 'wait';

    public const PUBLISHED = 'published';

    public const ABSENT = 'absent';

    /**
     * @param  array<string, mixed>  $data
     */
    private function __construct(
        public string $status,
        public array $data = [],
        public ?int $waitSeconds = null,
        public ?string $externalId = null,
        public ?string $url = null,
    ) {}

    /**
     * The step is finished; keep `$data` (platform IDs) in the checkpoint.
     *
     * @param  array<string, mixed>  $data
     */
    public static function done(array $data = []): self
    {
        return new self(self::DONE, $data);
    }

    /**
     * The platform is still processing: run the same step again after
     * `$seconds`. The worker is released in between.
     */
    public static function wait(int $seconds): self
    {
        return new self(self::WAIT, waitSeconds: max(1, $seconds));
    }

    /**
     * Only from `Publisher::reconcile()`: the platform is sure the step did
     * NOT happen, so it is safe to run it.
     */
    public static function absent(): self
    {
        return new self(self::ABSENT);
    }

    /**
     * The post is live.
     *
     * @param  array<string, mixed>  $data
     */
    public static function published(string $externalId, ?string $url = null, array $data = []): self
    {
        return new self(self::PUBLISHED, $data, externalId: $externalId, url: $url);
    }
}
