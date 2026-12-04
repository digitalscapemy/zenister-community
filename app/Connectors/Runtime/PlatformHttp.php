<?php

namespace App\Connectors\Runtime;

use App\Connectors\Exceptions\AuthExpired;
use App\Connectors\Exceptions\InvalidInput;
use App\Connectors\Exceptions\PermanentError;
use App\Connectors\Exceptions\RateLimited;
use App\Connectors\Exceptions\TransientError;
use App\Support\SafeHttp;
use App\Support\UnsafeUrlException;
use Closure;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;

/**
 * The HTTP client connectors use, and the one place that turns an HTTP
 * outcome into a typed ConnectorException.
 *
 * Everything goes through Laravel's Http client, so tests fake it.
 */
final class PlatformHttp
{
    public const TIMEOUT = 20;

    public const CONNECT_TIMEOUT = 5;

    /**
     * A client for a platform's own, fixed API host.
     */
    public static function client(): PendingRequest
    {
        return Http::timeout(self::TIMEOUT)
            ->connectTimeout(self::CONNECT_TIMEOUT)
            ->acceptJson()
            ->withUserAgent('Zenister/1.0 (+https://zenister.ai)');
    }

    /**
     * A client for a host the user named. SSRF-checked and pinned; see SafeHttp.
     *
     * @throws InvalidInput when the address is not one Zenister may call.
     */
    public static function userHost(string $url, ?string $field = null): PendingRequest
    {
        try {
            return SafeHttp::pending($url)->acceptJson();
        } catch (UnsafeUrlException $e) {
            throw new InvalidInput($e->getMessage(), $field, 'unsafe_url', $e);
        }
    }

    /**
     * Run a request; a network failure becomes a TransientError.
     *
     * @param  Closure(): Response  $request
     *
     * @throws TransientError
     */
    public static function send(string $label, Closure $request): Response
    {
        try {
            return $request();
        } catch (ConnectionException) {
            // The original message holds the URL, which can carry a token: do not chain it.
            throw new TransientError("{$label} did not answer. Try again in a moment.");
        }
    }

    /**
     * The exception for a failed response, by status code:
     * 401 = the channel's credentials, 429 = rate limit, 5xx = temporary,
     * anything else = refused for good.
     */
    public static function failure(string $label, Response $response, ?string $detail = null): ConnectorException
    {
        $status = $response->status();
        $detail = $detail !== null && $detail !== '' ? ': '.self::clip($detail) : '';

        return match (true) {
            $status === 401 => new AuthExpired("{$label} no longer accepts this connection. Reconnect the channel.", 'token_revoked', $status),
            $status === 429 => new RateLimited("{$label} is limiting requests. Try again later.", self::retryAfter($response), $status),
            $status >= 500 || $status === 408 => new TransientError("{$label} is having problems (HTTP {$status}). Try again in a moment.", $status),
            default => new PermanentError("{$label} refused the request (HTTP {$status}){$detail}.", 'platform_rejected', $status),
        };
    }

    /**
     * Seconds the platform asked us to wait, from `Retry-After`.
     */
    public static function retryAfter(Response $response): ?int
    {
        $header = $response->header('Retry-After');

        if ($header === '') {
            return null;
        }

        if (ctype_digit($header)) {
            return (int) $header;
        }

        $at = strtotime($header);

        return $at === false ? null : max(0, $at - time());
    }

    /**
     * A platform's own words, shortened and safe to show.
     */
    public static function clip(string $text): string
    {
        return mb_strimwidth(trim(preg_replace('/\s+/', ' ', strip_tags($text)) ?? ''), 0, 200, '…');
    }
}
