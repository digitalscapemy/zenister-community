<?php

namespace App\Connectors\Runtime;

/**
 * What the person has to do next to connect, as answered by
 * `AuthFlow::start()`.
 */
final readonly class ConnectChallenge
{
    /** Nothing: the input was all that is needed, finish right away. */
    public const NONE = 'none';

    /** Send the browser to `url`; the platform sends it back to the callback. */
    public const REDIRECT = 'redirect';

    /** Show `code`; the person posts it where the platform can see it, then asks to verify. */
    public const CODE = 'code';

    /**
     * @param  array<string, mixed>  $pending  Kept on the server and handed back to `finish()`.
     * @param  array<string, mixed>  $details  Not secret; shown with a code (bot username, ...).
     */
    private function __construct(
        public string $kind,
        public ?string $url = null,
        public ?string $code = null,
        public array $pending = [],
        public array $details = [],
    ) {}

    public static function none(): self
    {
        return new self(self::NONE);
    }

    /**
     * @param  array<string, mixed>  $pending
     */
    public static function redirect(string $url, array $pending = []): self
    {
        return new self(self::REDIRECT, url: $url, pending: $pending);
    }

    /**
     * @param  array<string, mixed>  $pending
     * @param  array<string, mixed>  $details
     */
    public static function code(string $code, array $pending = [], array $details = []): self
    {
        return new self(self::CODE, code: $code, pending: $pending, details: $details);
    }
}
