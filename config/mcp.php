<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Redirect Domains
    |--------------------------------------------------------------------------
    |
    | Where an OAuth client that registers itself (an MCP client such as
    | Claude) may send people back to. "*" allows any https address; plain
    | http is only ever accepted for a loopback address, whatever is listed
    | here (App\Mcp\OAuth\RegisterClientController).
    |
    */

    'redirect_domains' => [
        '*',
    ],

    /*
    |--------------------------------------------------------------------------
    | Allowed Custom Schemes
    |--------------------------------------------------------------------------
    |
    | Desktop clients come back through an app scheme instead of https.
    |
    */

    'custom_schemes' => [
        'claude',
        'cursor',
        'vscode',
    ],

    /*
    |--------------------------------------------------------------------------
    | Authorization Server
    |--------------------------------------------------------------------------
    |
    | The issuer in the OAuth metadata documents. Null = this app's own URL.
    |
    */

    'authorization_server' => null,

    /*
    |--------------------------------------------------------------------------
    | Tokens
    |--------------------------------------------------------------------------
    |
    | An agent's access token is short-lived and is renewed with a refresh
    | token that changes on every use. Revoking a connected app ends both.
    |
    */

    'access_token_minutes' => (int) env('MCP_ACCESS_TOKEN_MINUTES', 60),

    'refresh_token_days' => (int) env('MCP_REFRESH_TOKEN_DAYS', 30),

    /*
    |--------------------------------------------------------------------------
    | Tool calls
    |--------------------------------------------------------------------------
    |
    | Requests a workspace may send to /mcp per minute, and the largest file
    | `import_media_from_url` will download (each kind's own cap in
    | config/media.php still applies). The limit is the workspace's tier in
    | config/api.php `rate_tiers` (60, 600 or 1,200 by connected channels);
    | MCP_RATE_LIMIT sets one number for every workspace instead.
    |
    */

    'rate_limit_per_minute' => is_numeric(env('MCP_RATE_LIMIT')) ? (int) env('MCP_RATE_LIMIT') : null,

    'import_max_bytes' => (int) env('MCP_IMPORT_MAX_BYTES', 100 * 1024 * 1024),

    /*
    |--------------------------------------------------------------------------
    | Allowed Origins
    |--------------------------------------------------------------------------
    |
    | A browser-based MCP client sends an `Origin` header, and laravel/mcp
    | answers 403 unless the origin is allowed
    | (Laravel\Mcp\Server\Middleware\ValidateOrigin, which reads this key).
    | This app's own address (`app.url`) and localhost, 127.0.0.1 and [::1]
    | on any port always pass, so the default is empty. List other origins
    | as "https://host[:port]", separated by commas in MCP_ALLOWED_ORIGINS;
    | "*" allows every origin. Requests without an `Origin` header (desktop
    | and server clients) are never checked. The CORS headers that let a
    | browser read the answer are in config/cors.php.
    |
    */

    'allowed_origins' => array_values(array_filter(array_map(
        'trim',
        explode(',', (string) env('MCP_ALLOWED_ORIGINS', '')),
    ), fn (string $origin) => $origin !== '')),

    /*
    |--------------------------------------------------------------------------
    | MCP Clients
    |--------------------------------------------------------------------------
    |
    | Zenister is a server only; it does not call other MCP servers.
    |
    */

    'clients' => [],

];
