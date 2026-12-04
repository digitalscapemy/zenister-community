<?php

namespace App\Connectors\Contracts;

use App\Connectors\Runtime\AppCredentials;
use App\Connectors\Runtime\ConnectorException;

/**
 * For platforms made of many servers (Mastodon): there is no single
 * developer app, so one is registered on each server the first time someone
 * connects to it. The engine stores it in `connector_apps` with
 * `instance_host`; the connector only makes the HTTP call.
 */
interface RegistersInstanceApps
{
    /**
     * The server's host name, from what the person typed
     * ("mastodon.social", "https://mastodon.social/", "@me@mastodon.social").
     *
     * @param  array<string, mixed>  $input
     *
     * @throws ConnectorException InvalidInput when it is not a host Zenister may call.
     */
    public function instanceHost(array $input): string;

    /**
     * Register an app on the server.
     *
     * @param  AppCredentials  $defaults  The admin's defaults for the platform (app name, website).
     * @param  list<string>  $scopes
     * @return array<string, string> Credentials to store (client_id, client_secret, ...).
     *
     * @throws ConnectorException
     */
    public function registerApp(string $host, string $redirectUri, AppCredentials $defaults, array $scopes): array;
}
