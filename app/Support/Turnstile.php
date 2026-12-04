<?php

namespace App\Support;

use Illuminate\Support\Facades\Http;
use Throwable;

/**
 * Cloudflare Turnstile on the forms anybody can post to without an account
 * (register, forgot password). Keys come from /admin, Integrations.
 *
 * Off until a site key and a secret key are stored and the switch is on.
 * Once on, a form post without a token Cloudflare accepts is refused, also
 * when Cloudflare cannot be reached: a bot must not get through because a
 * check failed.
 */
final class Turnstile
{
    public const FIELD = 'cf-turnstile-response';

    private const VERIFY_URL = 'https://challenges.cloudflare.com/turnstile/v0/siteverify';

    public static function enabled(): bool
    {
        return (bool) config('services.turnstile.enabled')
            && filled(config('services.turnstile.site_key'))
            && filled(config('services.turnstile.secret_key'));
    }

    /**
     * The site key for the page, or null when the check is off.
     */
    public static function siteKey(): ?string
    {
        return self::enabled() ? (string) config('services.turnstile.site_key') : null;
    }

    public static function passes(mixed $token, ?string $ip): bool
    {
        if (! is_string($token) || $token === '' || strlen($token) > 2048) {
            return false;
        }

        try {
            $response = Http::asForm()
                ->acceptJson()
                ->connectTimeout(3)
                ->timeout(5)
                ->post(self::VERIFY_URL, array_filter([
                    'secret' => (string) config('services.turnstile.secret_key'),
                    'response' => $token,
                    'remoteip' => $ip,
                ]));

            return $response->successful() && $response->json('success') === true;
        } catch (Throwable $e) {
            report($e);

            return false;
        }
    }
}
