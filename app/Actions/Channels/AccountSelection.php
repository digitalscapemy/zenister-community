<?php

namespace App\Actions\Channels;

use App\Connectors\Runtime\ChannelProfile;
use App\Connectors\Runtime\ConnectedAccount;
use App\Connectors\Runtime\TokenSet;
use Carbon\CarbonImmutable;

/**
 * The accounts one sign-in returned, waiting for the person to choose which
 * of them become channels. Lives on the server only (AccountSelections); it
 * holds tokens, so nothing of it but names and pictures reaches the browser.
 */
final readonly class AccountSelection
{
    /** How long a person has to choose. */
    public const TTL_MINUTES = 15;

    /**
     * @param  string  $id  Random; the only thing the browser holds.
     * @param  string  $state  The `state` of the connect attempt the accounts came from.
     * @param  string|null  $appId  The developer app that issued the tokens (`connector_apps.id`).
     * @param  list<ConnectedAccount>  $accounts
     */
    public function __construct(
        public string $id,
        public string $platform,
        public int $teamId,
        public int $userId,
        public string $state,
        public CarbonImmutable $expiresAt,
        public array $accounts,
        public ?string $appId = null,
    ) {}

    public function isExpired(): bool
    {
        return $this->expiresAt->isPast();
    }

    public function account(string $externalId): ?ConnectedAccount
    {
        foreach ($this->accounts as $account) {
            if ($account->profile->externalId === $externalId) {
                return $account;
            }
        }

        return null;
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'id' => $this->id,
            'platform' => $this->platform,
            'team_id' => $this->teamId,
            'user_id' => $this->userId,
            'state' => $this->state,
            'expires_at' => $this->expiresAt->getTimestamp(),
            'app_id' => $this->appId,
            'accounts' => array_map(fn (ConnectedAccount $account) => [
                'kind' => $account->kind,
                'scopes' => $account->scopes,
                'profile' => [
                    'external_id' => $account->profile->externalId,
                    'name' => $account->profile->name,
                    'handle' => $account->profile->handle,
                    'avatar_url' => $account->profile->avatarUrl,
                    'profile_url' => $account->profile->profileUrl,
                    'metadata' => $account->profile->metadata,
                ],
                'tokens' => [
                    'access_token' => $account->tokens->accessToken,
                    'refresh_token' => $account->tokens->refreshToken,
                    'expires_at' => $account->tokens->expiresAt?->getTimestamp(),
                    'refresh_expires_at' => $account->tokens->refreshExpiresAt?->getTimestamp(),
                    'extra' => $account->tokens->extra,
                    'refreshable' => $account->tokens->refreshable,
                    'refresh_at' => $account->tokens->refreshAt?->getTimestamp(),
                ],
            ], $this->accounts),
        ];
    }

    /**
     * @param  array<string, mixed>|mixed  $data
     */
    public static function fromArray(mixed $data): ?self
    {
        if (! is_array($data) || ! isset($data['id'], $data['platform'], $data['team_id'], $data['user_id'], $data['state'], $data['expires_at'])
            || ! is_array($data['accounts'] ?? null)) {
            return null;
        }

        $time = fn (mixed $value): ?CarbonImmutable => is_numeric($value) ? CarbonImmutable::createFromTimestampUTC((int) $value) : null;
        $accounts = [];

        foreach ($data['accounts'] as $account) {
            $profile = (array) ($account['profile'] ?? []);
            $tokens = (array) ($account['tokens'] ?? []);

            $accounts[] = new ConnectedAccount(
                profile: new ChannelProfile(
                    externalId: (string) ($profile['external_id'] ?? ''),
                    name: (string) ($profile['name'] ?? ''),
                    handle: $profile['handle'] ?? null,
                    avatarUrl: $profile['avatar_url'] ?? null,
                    profileUrl: $profile['profile_url'] ?? null,
                    metadata: (array) ($profile['metadata'] ?? []),
                ),
                tokens: new TokenSet(
                    accessToken: $tokens['access_token'] ?? null,
                    refreshToken: $tokens['refresh_token'] ?? null,
                    expiresAt: $time($tokens['expires_at'] ?? null),
                    refreshExpiresAt: $time($tokens['refresh_expires_at'] ?? null),
                    extra: (array) ($tokens['extra'] ?? []),
                    refreshable: (bool) ($tokens['refreshable'] ?? false),
                    refreshAt: $time($tokens['refresh_at'] ?? null),
                ),
                kind: (string) ($account['kind'] ?? 'profile'),
                scopes: array_values(array_map('strval', (array) ($account['scopes'] ?? []))),
            );
        }

        return new self(
            id: (string) $data['id'],
            platform: (string) $data['platform'],
            teamId: (int) $data['team_id'],
            userId: (int) $data['user_id'],
            state: (string) $data['state'],
            expiresAt: CarbonImmutable::createFromTimestampUTC((int) $data['expires_at']),
            accounts: $accounts,
            appId: $data['app_id'] ?? null,
        );
    }
}
