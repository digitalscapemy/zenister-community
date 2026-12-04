<?php

namespace App\Connectors;

use App\Settings\Field;

/**
 * What /admin needs to know about one platform: how workspaces connect to
 * it, which developer app credentials it needs, and what to paste into the
 * platform's developer console.
 *
 * This is the admin half of the connector manifest described in
 * docs/ARCHITECTURE.md section 4.2 (`id`, `name`, `appReview`, `auth`,
 * `adminCredentialFields`, `requiredScopes`, `setup`). The publishing half
 * (post types, option schema, ops) is added when the connectors are built.
 */
final readonly class ConnectorDefinition
{
    /** OAuth 2 authorization code flow. */
    public const AUTH_OAUTH2 = 'oauth2';

    /** OAuth 2 with PKCE. */
    public const AUTH_OAUTH2_PKCE = 'oauth2_pkce';

    /** The person types credentials in (handle + app password). */
    public const AUTH_CREDENTIALS = 'credentials';

    /** OAuth against a server the person names; the app is registered per server. */
    public const AUTH_INSTANCE_OAUTH = 'instance_oauth';

    /** A shared bot plus a one-time code. */
    public const AUTH_BOT_CODE = 'bot_code';

    public const CAPABILITIES = ['publish', 'inbox', 'insights'];

    /**
     * @param  list<Field>  $credentialFields  Developer app credentials an admin fills in.
     * @param  array<string, list<string>>  $scopes  Capability (publish, inbox, insights) => scopes to request.
     * @param  list<string>  $capabilities  What the platform can do at all (the product spec section 4.4).
     * @param  list<string>  $optionalScopes  Publish scopes a channel can live without: asked for, but a connect that lacks them is still saved and only loses what they allow (media on X, Pages on LinkedIn).
     */
    public function __construct(
        public string $platform,
        public string $name,
        public string $channel,
        public string $auth,
        public array $credentialFields = [],
        public array $scopes = [],
        public array $capabilities = self::CAPABILITIES,
        public bool $appReview = false,
        public bool $hasRedirectUrl = true,
        public bool $hasWebhook = false,
        public ?string $consoleUrl = null,
        public ?string $note = null,
        public array $optionalScopes = [],
    ) {}

    /**
     * Path of the OAuth callback for this platform.
     */
    public function redirectPath(): ?string
    {
        return $this->hasRedirectUrl ? "/connect/{$this->platform}/callback" : null;
    }

    /**
     * Path the platform sends webhooks to. Addressed per app, so the right
     * signing secret is used (docs/ARCHITECTURE.md section 4.4).
     */
    public function webhookPath(string $appId): ?string
    {
        return $this->hasWebhook ? "/webhooks/platform/{$this->platform}/{$appId}" : null;
    }

    public function field(string $name): ?Field
    {
        foreach ($this->credentialFields as $field) {
            if ($field->name === $name) {
                return $field;
            }
        }

        return null;
    }

    /**
     * @return list<Field>
     */
    public function requiredFields(): array
    {
        return array_values(array_filter($this->credentialFields, fn (Field $field) => $field->required));
    }

    public function supports(string $capability): bool
    {
        return in_array($capability, $this->capabilities, true);
    }

    /**
     * Every scope across all capabilities, without duplicates.
     *
     * @return list<string>
     */
    public function allScopes(): array
    {
        return array_values(array_unique(array_merge(...array_values($this->scopes ?: [[]]))));
    }

    public function authLabel(): string
    {
        return match ($this->auth) {
            self::AUTH_OAUTH2 => 'OAuth 2.0',
            self::AUTH_OAUTH2_PKCE => 'OAuth 2.0 + PKCE',
            self::AUTH_CREDENTIALS => 'Credentials entered by the user',
            self::AUTH_INSTANCE_OAUTH => 'OAuth per server',
            self::AUTH_BOT_CODE => 'Shared bot + one-time code',
            default => $this->auth,
        };
    }
}
