<?php

namespace App\Connectors\Runtime;

use App\Connectors\Contracts\RegistersInstanceApps;
use App\Models\Connector;
use App\Models\ConnectorApp;

/**
 * Developer apps registered per server (Mastodon). The first connect to a
 * server registers an app there and stores it, encrypted, in
 * `connector_apps` with `instance_host`; later connects reuse it.
 */
class InstanceApps
{
    public function __construct(private ChannelContexts $contexts) {}

    /**
     * The app for a server, registering one when there is none or when the
     * stored one was made for another callback URL or fewer scopes.
     *
     * @param  list<string>  $scopes
     *
     * @throws ConnectorException
     */
    public function resolve(RegistersInstanceApps $connector, string $platform, string $host, string $redirectUri, array $scopes): ConnectorApp
    {
        $app = ConnectorApp::withTrashed()
            ->where('platform', $platform)
            ->where('instance_host', $host)
            ->first();

        if ($app !== null && ! $app->trashed() && $this->fits($app, $redirectUri, $scopes)) {
            return $app;
        }

        $credentials = $connector->registerApp($host, $redirectUri, $this->contexts->app($platform), $scopes);

        // `connector_apps.platform` references `connectors`.
        Connector::query()->firstOrCreate(['platform' => $platform]);

        $app ??= new ConnectorApp(['platform' => $platform, 'instance_host' => $host]);

        $app->fill([
            'label' => $host,
            'is_active' => false,
            'credentials' => $credentials,
            'credentials_hint' => null,
            'health' => 'ok',
        ]);
        $app->deleted_at = null;
        $app->save();

        return $app;
    }

    /**
     * @param  list<string>  $scopes
     */
    private function fits(ConnectorApp $app, string $redirectUri, array $scopes): bool
    {
        $credentials = $app->credentials ?? [];
        $registered = preg_split('/\s+/', (string) ($credentials['scopes'] ?? '')) ?: [];

        return filled($credentials['client_id'] ?? null)
            && filled($credentials['client_secret'] ?? null)
            && ($credentials['redirect_uri'] ?? null) === $redirectUri
            && array_diff($scopes, $registered) === [];
    }
}
