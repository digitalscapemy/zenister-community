<?php

/*
|--------------------------------------------------------------------------
| Trusted proxies
|--------------------------------------------------------------------------
|
| In production the app sits behind a reverse proxy that terminates TLS
| (Traefik on Easypanel). Laravel only believes the proxy's X-Forwarded-*
| headers when the proxy is listed here; without that it sees plain http and
| builds http:// links, redirects, OAuth callback URLs and signed URLs.
|
| TRUSTED_PROXIES is a comma-separated list of IPs or CIDR ranges, or "*" to
| trust whatever connects (fine when the container is only reachable through
| the proxy). Unset means no proxy is trusted, which is right for local dev.
|
| Read by Illuminate\Http\Middleware\TrustProxies.
|
*/

return [

    'proxies' => env('TRUSTED_PROXIES'),

];
