<?php

namespace App\Connectors\Runtime;

use App\Connectors\Exceptions\AppCredentialsError;

/**
 * The developer app (or shared bot) a connect flow or a channel runs on,
 * decrypted. Comes from `connector_apps`; never cached outside the request.
 */
final readonly class AppCredentials
{
    /**
     * @param  array<string, mixed>  $values  Field name => value, as saved in /admin.
     * @param  string|null  $appId  `connector_apps.id`; null when the platform needs no saved app.
     * @param  string|null  $apiVersion  The admin's API version override (`connectors.api_version`).
     */
    public function __construct(
        public string $platform,
        public array $values = [],
        public ?string $appId = null,
        public ?string $apiVersion = null,
    ) {}

    public function get(string $key, ?string $default = null): ?string
    {
        $value = $this->values[$key] ?? null;

        return is_scalar($value) && (string) $value !== '' ? (string) $value : $default;
    }

    /**
     * @throws AppCredentialsError when the admin has not filled the value in.
     */
    public function require(string $key): string
    {
        return $this->get($key)
            ?? throw new AppCredentialsError("This platform is not fully set up yet (missing {$key}).");
    }
}
