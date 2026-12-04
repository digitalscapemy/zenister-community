<?php

/*
|--------------------------------------------------------------------------
| Cross-origin requests
|--------------------------------------------------------------------------
|
| Which addresses a page on another site may call from the browser. Only
| what is meant for other software is listed; the app itself (its screens,
| the sign-in and the consent page of `/oauth/authorize`) is never called
| across origins and is left out on purpose.
|
|   api/*          the public API (docs/API.md). A request carries its key
|                  in the Authorization header, never a cookie.
|   mcp            the MCP server. Browser-based MCP clients send JSON-RPC
|                  to it with a bearer token. Which origins the server then
|                  accepts is laravel/mcp's own check (`mcp.allowed_origins`
|                  in config/mcp.php; this app and localhost always pass):
|                  the headers here only let the browser read the answer.
|   mcp/admin      the superadmin MCP server, the same way.
|   .well-known/*  where an MCP client finds out how to sign in (RFC 9728
|                  and RFC 8414). Read before it has any token.
|   oauth/register dynamic client registration (RFC 7591).
|   oauth/token    code for tokens, and refresh. Public clients with PKCE:
|                  nothing here is protected by a cookie.
|
| No cookies cross origins (`supports_credentials` is false), so allowing
| every origin gives a page nothing it could not do with the token it
| already holds.
|
*/

return [

    'paths' => ['api/*', 'mcp', 'mcp/admin', '.well-known/*', 'oauth/register', 'oauth/token'],

    'allowed_methods' => ['GET', 'POST', 'PUT', 'PATCH', 'DELETE', 'OPTIONS'],

    'allowed_origins' => ['*'],

    'allowed_origins_patterns' => [],

    // What clients send: the credential, JSON, the API's idempotency key and MCP's own headers.
    'allowed_headers' => [
        'Authorization',
        'Content-Type',
        'Accept',
        'Idempotency-Key',
        'Mcp-Session-Id',
        'Mcp-Protocol-Version',
        'Last-Event-ID',
    ],

    // What a page may read from the answer: where to sign in (401 from /mcp),
    // the MCP session, and the API's request ID and limits.
    'exposed_headers' => [
        'WWW-Authenticate',
        'Mcp-Session-Id',
        'Request-Id',
        'Retry-After',
        'RateLimit-Limit',
        'RateLimit-Remaining',
        'RateLimit-Reset',
        'Idempotent-Replayed',
    ],

    // How long a browser may remember the answer to a preflight, in seconds.
    'max_age' => 3600,

    'supports_credentials' => false,

];
