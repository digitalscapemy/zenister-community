<?php

namespace App\Connectors;

use App\Models\Connector;
use App\Models\ConnectorApp;

/**
 * Reads the admin side of the connectors: the switches per platform and the
 * developer app credentials.
 *
 *     $apps = app(ConnectorApps::class);
 *     $apps->isEnabled('facebook');              // configured and switched on
 *     $apps->credentials('facebook');            // ['app_id' => ..., 'app_secret' => ...]
 *     $apps->credential('telegram', 'bot_token');
 *     $apps->allows('facebook', 'inbox');        // capability switch
 *
 * Bound as a scoped singleton: decrypted credentials are kept in memory for
 * the current request or job only and never put in the cache.
 */
class ConnectorApps
{
    public const STATUS_NOT_CONFIGURED = 'not_configured';

    public const STATUS_CONFIGURED = 'configured';

    public const STATUS_ENABLED = 'enabled';

    /** @var array<string, Connector>|null */
    private ?array $connectors = null;

    /** @var array<string, ConnectorApp>|null */
    private ?array $activeApps = null;

    public function __construct(private ConnectorCatalog $catalog) {}

    /**
     * The switches for a platform. A platform nobody has touched yet gets an
     * unsaved row with the defaults (disabled).
     */
    public function connector(string $platform): Connector
    {
        if ($this->connectors === null) {
            $this->connectors = [];

            foreach (Connector::query()->get() as $connector) {
                $this->connectors[$connector->platform] = $connector;
            }
        }

        return $this->connectors[$platform] ?? new Connector(['platform' => $platform]);
    }

    /**
     * The app used for new connections on a platform.
     */
    public function activeApp(string $platform): ?ConnectorApp
    {
        if ($this->activeApps === null) {
            $this->activeApps = [];

            $apps = ConnectorApp::query()
                ->where('is_active', true)
                ->whereNull('instance_host')
                ->get();

            foreach ($apps as $app) {
                $this->activeApps[$app->platform] = $app;
            }
        }

        return $this->activeApps[$platform] ?? null;
    }

    /**
     * Decrypted credentials of the platform's active app, with the
     * definition's defaults for fields nobody filled in.
     *
     * @return array<string, mixed>
     */
    public function credentials(string $platform): array
    {
        $defaults = [];

        foreach ($this->catalog->get($platform)->credentialFields ?? [] as $field) {
            if ($field->default !== null) {
                $defaults[$field->name] = $field->default;
            }
        }

        return array_merge($defaults, $this->activeApp($platform)->credentials ?? []);
    }

    public function credential(string $platform, string $field): mixed
    {
        return $this->credentials($platform)[$field] ?? null;
    }

    /**
     * Whether every required credential of the platform is filled in.
     * Platforms that need no developer app are always configured.
     */
    public function isConfigured(string $platform): bool
    {
        $definition = $this->catalog->get($platform);

        if ($definition === null) {
            return false;
        }

        $credentials = $this->credentials($platform);

        foreach ($definition->requiredFields() as $field) {
            if (blank($credentials[$field->name] ?? null)) {
                return false;
            }
        }

        return true;
    }

    /**
     * Whether workspaces may connect and publish to the platform.
     */
    public function isEnabled(string $platform): bool
    {
        return $this->isConfigured($platform) && $this->connector($platform)->enabled;
    }

    /**
     * Whether a capability (publish, inbox, insights) is on for the platform.
     */
    public function allows(string $platform, string $capability): bool
    {
        $definition = $this->catalog->get($platform);

        if ($definition === null || ! $definition->supports($capability) || ! $this->isEnabled($platform)) {
            return false;
        }

        return (bool) $this->connector($platform)->getAttribute("{$capability}_enabled");
    }

    /**
     * not_configured, configured, or enabled.
     */
    public function status(string $platform): string
    {
        if (! $this->isConfigured($platform)) {
            return self::STATUS_NOT_CONFIGURED;
        }

        return $this->connector($platform)->enabled ? self::STATUS_ENABLED : self::STATUS_CONFIGURED;
    }

    /**
     * Drop what was read, after an admin saves.
     */
    public function flush(): void
    {
        $this->connectors = null;
        $this->activeApps = null;
    }
}
