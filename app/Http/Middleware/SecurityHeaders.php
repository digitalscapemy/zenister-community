<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Vite;
use Symfony\Component\HttpFoundation\Response;

/**
 * The security headers of every response (config/security.php):
 *
 * - nosniff, a referrer policy, and no framing by anyone (the OAuth consent
 *   page of `/oauth/authorize` and every screen with a button on it must
 *   not be drawn inside another site);
 * - HSTS on https, outside the local environment;
 * - a Content-Security-Policy on the app's HTML pages. Scripts run only
 *   from this origin and carry a per-response nonce (Vite adds it to the
 *   tags it writes); no inline script, no eval. /admin gets a short
 *   policy only: Filament and Livewire cannot run under the strict one.
 *
 * A header a controller has set itself is left as it is (the media file
 * route and the upload page set stricter ones).
 */
class SecurityHeaders
{
    /**
     * @param  Closure(Request): (Response)  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        $strict = $this->strictPolicyApplies($request);

        // Before anything renders: Vite puts this nonce on its script and style tags.
        $nonce = $strict ? Vite::useCspNonce() : null;

        $response = $next($request);

        $headers = $response->headers;

        $this->setUnlessPresent($response, 'X-Content-Type-Options', 'nosniff');
        $this->setUnlessPresent($response, 'Referrer-Policy', 'strict-origin-when-cross-origin');
        $this->setUnlessPresent($response, 'X-Frame-Options', 'DENY');
        $this->setUnlessPresent($response, 'Permissions-Policy', 'camera=(), microphone=(), geolocation=(), payment=(), usb=()');

        if ($request->isSecure() && ! app()->environment('local') && config('security.hsts.enabled')) {
            $this->setUnlessPresent($response, 'Strict-Transport-Security', 'max-age='.(int) config('security.hsts.max_age')
                .(config('security.hsts.include_subdomains') ? '; includeSubDomains' : ''));
        }

        if (! config('security.csp.enabled') || $headers->has('Content-Security-Policy') || ! $this->isHtml($response)) {
            return $response;
        }

        // The framework's own error page in debug mode writes inline script.
        if (config('app.debug') && $response->getStatusCode() >= 500) {
            return $response;
        }

        $headers->set(
            $strict && config('security.csp.report_only') ? 'Content-Security-Policy-Report-Only' : 'Content-Security-Policy',
            $strict ? $this->strictPolicy((string) $nonce) : "frame-ancestors 'none'; base-uri 'self'; object-src 'none'",
        );

        return $response;
    }

    /**
     * Everything except the admin panel and the tools that live next to it.
     */
    private function strictPolicyApplies(Request $request): bool
    {
        return ! $request->is('admin', 'admin/*', 'livewire/*', 'livewire-*', 'filament/*', '_inertia/*');
    }

    private function strictPolicy(string $nonce): string
    {
        $directives = [
            'default-src' => ["'self'"],
            // Turnstile is the only script from elsewhere (register, forgot password).
            'script-src' => ["'self'", "'nonce-{$nonce}'", 'https://challenges.cloudflare.com'],
            // Motion and the UI library position things with inline styles.
            'style-src' => ["'self'", "'unsafe-inline'"],
            // Avatars and previews come from the platforms, media from storage.
            'img-src' => ["'self'", 'data:', 'blob:', 'https:'],
            'media-src' => ["'self'", 'blob:', 'https:'],
            'font-src' => ["'self'", 'data:'],
            // Uploads go straight to storage (presigned addresses), over https.
            'connect-src' => ["'self'", 'https:'],
            'frame-src' => ['https://challenges.cloudflare.com'],
            'worker-src' => ["'self'", 'blob:'],
            'object-src' => ["'none'"],
            'base-uri' => ["'self'"],
            'frame-ancestors' => ["'none'"],
        ];

        // The Vite dev server (`pnpm run dev`) is another origin, with a websocket.
        if (Vite::isRunningHot()) {
            $dev = rtrim((string) Vite::asset(''), '/');
            $socket = (string) preg_replace('/^http/', 'ws', $dev);

            foreach (['script-src', 'style-src', 'img-src', 'font-src'] as $directive) {
                $directives[$directive][] = $dev;
            }

            $directives['connect-src'][] = $dev;
            $directives['connect-src'][] = $socket;
        }

        foreach ((array) config('security.csp.extra', []) as $directive => $sources) {
            foreach (preg_split('/\s+/', trim((string) $sources), -1, PREG_SPLIT_NO_EMPTY) ?: [] as $source) {
                if (isset($directives[$directive])) {
                    $directives[$directive][] = $source;
                }
            }
        }

        return collect($directives)
            ->map(fn (array $sources, string $directive) => $directive.' '.implode(' ', $sources))
            ->implode('; ');
    }

    private function isHtml(Response $response): bool
    {
        return str_contains(strtolower((string) $response->headers->get('Content-Type', 'text/html')), 'text/html');
    }

    private function setUnlessPresent(Response $response, string $header, string $value): void
    {
        if (! $response->headers->has($header)) {
            $response->headers->set($header, $value);
        }
    }
}
