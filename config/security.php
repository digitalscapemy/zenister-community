<?php

/*
|--------------------------------------------------------------------------
| Security headers
|--------------------------------------------------------------------------
|
| Sent with every response by App\Http\Middleware\SecurityHeaders.
|
*/

return [

    /*
    | Strict-Transport-Security. Only ever sent on an https request, and
    | never in the local environment. `include_subdomains` is off by
    | default: switch it on (and consider preloading) only when every
    | subdomain of the site's domain is served over https.
    */
    'hsts' => [
        'enabled' => (bool) env('SECURITY_HSTS', true),
        'max_age' => (int) env('SECURITY_HSTS_MAX_AGE', 31536000),
        'include_subdomains' => (bool) env('SECURITY_HSTS_SUBDOMAINS', false),
    ],

    /*
    | Content-Security-Policy for the app's own pages (not /admin: Filament
    | and Livewire need inline script and eval, so the panel only gets
    | `frame-ancestors`, `base-uri` and `object-src`).
    |
    | `report_only` sends the policy as Content-Security-Policy-Report-Only:
    | the browser reports what it would have blocked and blocks nothing.
    | Use it to try a change of policy on staging first.
    */
    'csp' => [
        'enabled' => (bool) env('SECURITY_CSP', true),
        'report_only' => (bool) env('SECURITY_CSP_REPORT_ONLY', false),

        // Extra sources per directive, space separated: for a CDN, an
        // analytics script or an error reporter that is added later.
        'extra' => [
            'script-src' => env('SECURITY_CSP_SCRIPT_SRC', ''),
            'style-src' => env('SECURITY_CSP_STYLE_SRC', ''),
            'connect-src' => env('SECURITY_CSP_CONNECT_SRC', ''),
            'img-src' => env('SECURITY_CSP_IMG_SRC', ''),
            'font-src' => env('SECURITY_CSP_FONT_SRC', ''),
            'frame-src' => env('SECURITY_CSP_FRAME_SRC', ''),
        ],
    ],

];
