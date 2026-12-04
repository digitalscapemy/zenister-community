<?php

namespace App\Connectors\OAuth;

use App\Connectors\Exceptions\AuthExpired;
use App\Connectors\Exceptions\InvalidInput;
use App\Connectors\Exceptions\RateLimited;
use App\Connectors\Exceptions\TransientError;
use App\Connectors\Runtime\AppCredentials;
use App\Connectors\Runtime\ChannelContext;
use App\Connectors\Runtime\PlatformHttp;
use App\Connectors\Runtime\TokenSet;
use Carbon\CarbonImmutable;

/**
 * Instagram Login and Threads: the code is exchanged for a short-lived
 * token, which is swapped for a long-lived one (60 days). There is no
 * refresh token; the long-lived token refreshes itself while it is valid.
 *
 * @mixin OAuth2Connector
 */
trait SwapsForLongLivedToken
{
    /** Lifetime Meta documents for long-lived tokens, used when the answer has no `expires_in`. */
    private const LONG_LIVED_SECONDS = 5_184_000;

    /** https://graph.instagram.com or https://graph.threads.net */
    abstract protected function graphHost(): string;

    /** "ig" or "th": the prefix of the exchange and refresh grant types. */
    abstract protected function grantPrefix(): string;

    protected function afterExchange(array $payload, AppCredentials $app): array
    {
        $url = $this->graphHost().'/access_token';

        $response = PlatformHttp::send($this->label(), fn () => $this->http($url)->get($url, [
            'grant_type' => $this->grantPrefix().'_exchange_token',
            'client_secret' => $app->require($this->clientSecretField),
            'access_token' => $payload['access_token'],
        ]));

        $body = (array) ($response->json() ?? []);

        if ($response->failed() || ! is_string($body['access_token'] ?? null)) {
            if ($response->status() >= 500) {
                throw new TransientError("{$this->label()} is having problems (HTTP {$response->status()}). Try again in a moment.", $response->status());
            }

            throw new InvalidInput("{$this->label()} did not issue a long-lived token. Try connecting again.", reason: 'oauth_failed');
        }

        return [...$payload, 'access_token' => $body['access_token'], 'expires_in' => $body['expires_in'] ?? self::LONG_LIVED_SECONDS];
    }

    public function refresh(ChannelContext $ctx): TokenSet
    {
        $url = $this->graphHost().'/refresh_access_token';

        $response = PlatformHttp::send($this->label(), fn () => $this->http($url)->get($url, [
            'grant_type' => $this->grantPrefix().'_refresh_token',
            'access_token' => $this->accessToken($ctx),
        ]));

        $body = (array) ($response->json() ?? []);

        if ($response->successful() && is_string($body['access_token'] ?? null)) {
            return $this->tokenSet($body, $ctx->tokens);
        }

        $status = $response->status();
        // 190 is Meta's "access token is invalid or expired".
        $code = is_array($body['error'] ?? null) ? ($body['error']['code'] ?? null) : null;

        throw match (true) {
            $status === 429 => new RateLimited("{$this->label()} is limiting requests. Try again later.", PlatformHttp::retryAfter($response)),
            $status === 401 || (int) $code === 190 => new AuthExpired("{$this->label()} access expired or was revoked. Reconnect the channel.", 'token_revoked', $status),
            default => new TransientError("{$this->label()} could not refresh the connection (HTTP {$status}). It will be retried.", $status),
        };
    }

    protected function tokenSet(array $payload, ?TokenSet $previous = null): TokenSet
    {
        $expiresAt = CarbonImmutable::now()->addSeconds((int) ($payload['expires_in'] ?? self::LONG_LIVED_SECONDS));

        return new TokenSet(
            accessToken: (string) $payload['access_token'],
            expiresAt: $expiresAt,
            extra: $previous->extra ?? [],
            refreshable: true,
            // Meta refreshes tokens that are at least a day old and not expired.
            refreshAt: $expiresAt->subDays(7),
        );
    }
}
