<?php

namespace App\Connectors\Runtime;

use Carbon\CarbonImmutable;

/**
 * The secrets of one channel, decrypted. Stored in `channel_credentials`.
 */
final readonly class TokenSet
{
    /**
     * @param  array<string, mixed>  $extra  Other secrets (an application password's username, ...).
     * @param  bool  $refreshable  False = the channel must be reconnected when the token expires.
     * @param  CarbonImmutable|null  $refreshAt  When to refresh proactively; null = a margin before `expiresAt`.
     */
    public function __construct(
        public ?string $accessToken = null,
        public ?string $refreshToken = null,
        public ?CarbonImmutable $expiresAt = null,
        public ?CarbonImmutable $refreshExpiresAt = null,
        public array $extra = [],
        public bool $refreshable = false,
        public ?CarbonImmutable $refreshAt = null,
    ) {}

    public function isExpired(int $leewaySeconds = 60): bool
    {
        return $this->expiresAt !== null && $this->expiresAt->subSeconds($leewaySeconds)->isPast();
    }
}
