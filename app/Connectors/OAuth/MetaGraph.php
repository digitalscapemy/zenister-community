<?php

namespace App\Connectors\OAuth;

use App\Connectors\Exceptions\AuthExpired;
use App\Connectors\Exceptions\PermanentError;
use App\Connectors\Exceptions\RateLimited;
use App\Connectors\Exceptions\TransientError;
use App\Connectors\Runtime\ConnectorException;
use App\Connectors\Runtime\PlatformHttp;
use Illuminate\Http\Client\Response;

/**
 * Calls to Meta's Graph-style APIs (graph.facebook.com, graph.instagram.com,
 * graph.threads.net) and the one place their errors are classified.
 *
 * The token travels in the Authorization header, never in the address, so
 * it cannot end up in a log line or an error message.
 */
final class MetaGraph
{
    /** Token invalid, expired, or the grant was removed. */
    private const AUTH_CODES = [190, 102, 2500];

    private const AUTH_SUBCODES = [458, 459, 460, 463, 464, 467];

    /** A permission the channel needs is missing (the person has to connect again and allow it). */
    private const PERMISSION_CODES = [10];

    private const RATE_LIMIT_CODES = [4, 17, 32, 341, 613, 1349125, 80001, 80002, 80003, 80004, 80005, 80006, 80008, 80014];

    /** Instagram's publishing limit for a rolling 24 hours. */
    private const RATE_LIMIT_SUBCODES = [2207042];

    /** The account is restricted or the action was blocked to protect the community. */
    private const RESTRICTED_SUBCODES = [2207050, 2207051];

    private const RESTRICTED_CODES = [368, 1390008, 1363005, 1363042];

    /** The media file or the caption has to change (format, size, ratio, tags). */
    private const CONTENT_SUBCODES = [2207004, 2207005, 2207009, 2207010, 2207023, 2207026, 2207028, 2207035, 2207036, 2207037, 2207040, 2207057];

    private const CONTENT_CODES = [506, 6000, 9004, 36000, 36003, 1363020, 1363022, 1363023, 1363024, 1363025, 1363026, 1363031, 1363032, 1366046];

    /** Meta could not fetch or prepare the media right now; a container is not ready yet. */
    private const TRANSIENT_SUBCODES = [2207001, 2207003, 2207006, 2207008, 2207020, 2207027, 2207032, 2207052, 2207053, 4279009];

    private const TRANSIENT_CODES = [1, 2, 24, 9007, 1363019, 1363021, 1363030, 1363033, 1363037, 1363041, 1363045];

    /**
     * @param  array<string, mixed>  $query
     * @return array<string, mixed>
     *
     * @throws ConnectorException
     */
    public static function get(string $label, string $url, string $token, array $query = [], ?string $appSecret = null): array
    {
        $query = self::withProof($query, $token, $appSecret);

        return self::answer($label, PlatformHttp::send($label, fn () => PlatformHttp::client()->withToken($token)->get($url, $query)));
    }

    /**
     * @param  array<string, mixed>  $body
     * @return array<string, mixed>
     *
     * @throws ConnectorException
     */
    public static function post(string $label, string $url, string $token, array $body = [], ?string $appSecret = null): array
    {
        $body = self::withProof(array_filter($body, fn ($value) => $value !== null && $value !== ''), $token, $appSecret);

        return self::answer($label, PlatformHttp::send($label, fn () => PlatformHttp::client()->withToken($token)->post($url, $body)));
    }

    /**
     * @throws ConnectorException
     */
    public static function delete(string $label, string $url, string $token, ?string $appSecret = null): void
    {
        $query = self::withProof([], $token, $appSecret);

        self::answer($label, PlatformHttp::send($label, fn () => PlatformHttp::client()->withToken($token)->delete($url, $query)));
    }

    /**
     * The exception for a failed Graph response. Subcodes are looked at
     * before codes: Instagram reports user mistakes under codes that would
     * otherwise read as temporary.
     */
    public static function failure(string $label, Response $response): ConnectorException
    {
        $status = $response->status();
        $error = $response->json('error');
        $error = is_array($error) ? $error : [];

        $code = is_numeric($error['code'] ?? null) ? (int) $error['code'] : null;
        $subcode = is_numeric($error['error_subcode'] ?? null) ? (int) $error['error_subcode'] : null;
        $said = PlatformHttp::clip((string) ($error['error_user_msg'] ?? $error['message'] ?? $response->json('error_message') ?? ''));
        $detail = $said !== '' ? ": {$said}" : '';
        $reason = $code === null ? null : 'meta_'.$code.($subcode === null ? '' : "_{$subcode}");

        if (in_array($code, self::AUTH_CODES, true) || in_array($subcode, self::AUTH_SUBCODES, true)) {
            return new AuthExpired("{$label} access expired or was removed. Reconnect the channel.", 'token_revoked', $status);
        }

        if (in_array($subcode, self::RATE_LIMIT_SUBCODES, true)) {
            return new RateLimited("{$label} has reached its publishing limit for today. It will be tried again later.", 3600, $status);
        }

        if (in_array($subcode, self::RESTRICTED_SUBCODES, true)) {
            return new PermanentError("{$label} is restricting this account{$detail}.", 'account_restricted', $status);
        }

        if (in_array($subcode, self::CONTENT_SUBCODES, true)) {
            return new PermanentError("{$label} did not accept the post{$detail}.", 'media_rejected', $status);
        }

        if (in_array($subcode, self::TRANSIENT_SUBCODES, true) || ($error['is_transient'] ?? false) === true) {
            return new TransientError("{$label} could not do this right now{$detail}. It will be tried again.", $status);
        }

        if (in_array($code, self::RATE_LIMIT_CODES, true) || $status === 429) {
            return new RateLimited("{$label} is limiting requests. Try again later.", PlatformHttp::retryAfter($response), $status);
        }

        if (in_array($code, self::TRANSIENT_CODES, true)) {
            return new TransientError("{$label} could not do this right now{$detail}. It will be tried again.", $status);
        }

        if (in_array($code, self::PERMISSION_CODES, true) || ($code !== null && $code >= 200 && $code < 300)) {
            return new AuthExpired("{$label} says a permission this channel needs is missing. Reconnect the channel and allow everything it asks for.", 'permission_missing', $status);
        }

        if (in_array($code, self::RESTRICTED_CODES, true)) {
            return new PermanentError("{$label} blocked this post{$detail}.", 'account_restricted', $status);
        }

        if (in_array($code, self::CONTENT_CODES, true)) {
            return new PermanentError("{$label} did not accept the post{$detail}.", $code === 506 ? 'duplicate_content' : 'media_rejected', $status);
        }

        if ($status === 401) {
            return new AuthExpired("{$label} access expired or was removed. Reconnect the channel.", 'token_revoked', $status);
        }

        if ($status >= 500 || $status === 408) {
            // Meta's own words (and code) say which call broke; without them a stuck 500 cannot be traced.
            $said500 = $detail === '' ? '' : $detail.($code === null ? '' : " (code {$code})");

            return new TransientError("{$label} is having problems (HTTP {$status}{$said500}). Try again in a moment.", $status);
        }

        return new PermanentError("{$label} refused the request{$detail}.", $reason ?? 'platform_rejected', $status);
    }

    /**
     * For a health check: a 4xx that is not temporary means the account or
     * Page is no longer reachable with this token (Meta answers a removed
     * Page with code 100), so the channel has to be reconnected.
     */
    public static function asHealth(string $label, ConnectorException $e): ConnectorException
    {
        if ($e instanceof PermanentError && $e->httpStatus !== null && $e->httpStatus >= 400 && $e->httpStatus < 500) {
            return new AuthExpired("{$label} no longer gives access to this account. Reconnect the channel.", 'token_revoked', $e->httpStatus);
        }

        return $e;
    }

    /**
     * HMAC of the token with the app secret, for apps with "Require app secret" switched on.
     */
    public static function proof(string $token, string $appSecret): string
    {
        return hash_hmac('sha256', $token, $appSecret);
    }

    /**
     * @return array<string, mixed>
     *
     * @throws ConnectorException
     */
    private static function answer(string $label, Response $response): array
    {
        if ($response->failed() || is_array($response->json('error'))) {
            throw self::failure($label, $response);
        }

        return (array) ($response->json() ?? []);
    }

    /**
     * @param  array<string, mixed>  $params
     * @return array<string, mixed>
     */
    private static function withProof(array $params, string $token, ?string $appSecret): array
    {
        return $appSecret === null || $appSecret === '' ? $params : [...$params, 'appsecret_proof' => self::proof($token, $appSecret)];
    }
}
