<?php

namespace App\Connectors\Runtime;

use Carbon\CarbonImmutable;

/**
 * A connect that has started and not finished. Kept in the user's session
 * between the redirect and the callback (or between showing a code and
 * verifying it), which is what binds `state` to the session; it also names
 * the workspace and the user, and both are checked again on the way back.
 */
final readonly class PendingConnect
{
    /** How long a person has to come back from the platform. */
    public const TTL_MINUTES = 15;

    /**
     * @param  string|null  $channelId  Set when reconnecting an existing channel.
     * @param  string|null  $appId  The developer app the flow runs on (`connector_apps.id`).
     * @param  list<string>  $scopes
     * @param  array<string, mixed>  $pending  What the connector asked to keep (PKCE verifier, code).
     * @param  string|null  $code  The one-time code to show again, for code flows.
     * @param  array<string, mixed>  $details  Shown with the code (bot username).
     */
    public function __construct(
        public string $platform,
        public string $state,
        public int $teamId,
        public int $userId,
        public CarbonImmutable $expiresAt,
        public ?string $channelId = null,
        public ?string $appId = null,
        public array $scopes = [],
        public array $pending = [],
        public ?string $code = null,
        public array $details = [],
    ) {}

    public static function sessionKey(string $platform): string
    {
        return "connect.{$platform}";
    }

    public function isExpired(): bool
    {
        return $this->expiresAt->isPast();
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'platform' => $this->platform,
            'state' => $this->state,
            'team_id' => $this->teamId,
            'user_id' => $this->userId,
            'expires_at' => $this->expiresAt->getTimestamp(),
            'channel_id' => $this->channelId,
            'app_id' => $this->appId,
            'scopes' => $this->scopes,
            'pending' => $this->pending,
            'code' => $this->code,
            'details' => $this->details,
        ];
    }

    /**
     * @param  array<string, mixed>|mixed  $data
     */
    public static function fromArray(mixed $data): ?self
    {
        if (! is_array($data) || ! isset($data['platform'], $data['state'], $data['team_id'], $data['user_id'], $data['expires_at'])) {
            return null;
        }

        return new self(
            platform: (string) $data['platform'],
            state: (string) $data['state'],
            teamId: (int) $data['team_id'],
            userId: (int) $data['user_id'],
            expiresAt: CarbonImmutable::createFromTimestampUTC((int) $data['expires_at']),
            channelId: $data['channel_id'] ?? null,
            appId: $data['app_id'] ?? null,
            scopes: array_values((array) ($data['scopes'] ?? [])),
            pending: (array) ($data['pending'] ?? []),
            code: $data['code'] ?? null,
            details: (array) ($data['details'] ?? []),
        );
    }
}
