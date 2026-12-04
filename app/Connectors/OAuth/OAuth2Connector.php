<?php

namespace App\Connectors\OAuth;

use App\Connectors\ConnectorCatalog;
use App\Connectors\ConnectorDefinition;
use App\Connectors\Contracts\AuthFlow;
use App\Connectors\Contracts\Connector;
use App\Connectors\Exceptions\AppCredentialsError;
use App\Connectors\Exceptions\AuthExpired;
use App\Connectors\Exceptions\InvalidInput;
use App\Connectors\Exceptions\RateLimited;
use App\Connectors\Exceptions\TransientError;
use App\Connectors\Manifest\Manifest;
use App\Connectors\Runtime\AppCredentials;
use App\Connectors\Runtime\ChannelContext;
use App\Connectors\Runtime\ChannelProfile;
use App\Connectors\Runtime\ConnectAttempt;
use App\Connectors\Runtime\ConnectChallenge;
use App\Connectors\Runtime\ConnectedAccount;
use App\Connectors\Runtime\ConnectorException;
use App\Connectors\Runtime\PlatformHttp;
use App\Connectors\Runtime\TokenSet;
use Carbon\CarbonImmutable;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Str;

/**
 * The OAuth 2 authorization code flow, once, for every platform that uses
 * it: build the authorize URL (with PKCE where the platform wants it),
 * exchange the code, refresh, and classify token endpoint errors.
 *
 * A platform class sets the endpoints and its quirks through the protected
 * properties and hooks, and says how to read the account's profile.
 */
abstract class OAuth2Connector implements AuthFlow, Connector
{
    /** Name of the admin credential field holding the client ID. */
    protected string $clientIdField = 'client_id';

    /** Name of the admin credential field holding the client secret. */
    protected string $clientSecretField = 'client_secret';

    /** What the platform calls the client ID in requests (TikTok: client_key). */
    protected string $clientIdParam = 'client_id';

    /** Between scopes in the authorize URL: a space by the standard, a comma for some. */
    protected string $scopeSeparator = ' ';

    /** Send a PKCE S256 challenge. */
    protected bool $pkce = false;

    /** Send the client credentials as HTTP Basic instead of in the body. */
    protected bool $basicAuth = false;

    /** `channels.kind` of what this platform connects. */
    protected string $kind = 'profile';

    public function __construct(protected ConnectorCatalog $catalog) {}

    abstract protected function platform(): string;

    abstract protected function authorizeUrl(AppCredentials $app): string;

    abstract protected function tokenUrl(AppCredentials $app): string;

    /**
     * Read the account behind an access token. One call where possible.
     *
     * @throws ConnectorException
     */
    abstract protected function profile(string $accessToken, AppCredentials $app): ChannelProfile;

    public function manifest(): Manifest
    {
        return new Manifest($this->definition());
    }

    public function auth(): AuthFlow
    {
        return $this;
    }

    public function health(ChannelContext $ctx): ChannelProfile
    {
        return $this->profile($this->accessToken($ctx), $ctx->app);
    }

    public function inputRules(): array
    {
        return [];
    }

    public function start(ConnectAttempt $attempt): ConnectChallenge
    {
        $query = [
            'response_type' => 'code',
            $this->clientIdParam => $attempt->app->require($this->clientIdField),
            'redirect_uri' => $attempt->redirectUri,
            'scope' => implode($this->scopeSeparator, $attempt->scopes),
            'state' => $attempt->state,
            ...$this->authorizeParams($attempt),
        ];

        $pending = [];

        if ($this->pkce) {
            // 64 characters from the unreserved set (RFC 7636 asks for 43 to 128).
            $verifier = Str::random(64);
            $pending['code_verifier'] = $verifier;
            $query['code_challenge'] = self::pkceChallenge($verifier);
            $query['code_challenge_method'] = 'S256';
        }

        $url = $this->authorizeUrl($attempt->app).'?'.http_build_query($query, '', '&', PHP_QUERY_RFC3986);

        return ConnectChallenge::redirect($url, $pending);
    }

    public function finish(ConnectAttempt $attempt, array $callback): array
    {
        if (isset($callback['error'])) {
            $error = (string) $callback['error'];
            $detail = PlatformHttp::clip((string) ($callback['error_description'] ?? $callback['error_reason'] ?? ''));

            throw new InvalidInput(
                in_array($error, ['access_denied', 'user_cancelled_authorize', 'user_cancelled_login'], true)
                    ? "You cancelled the {$this->label()} sign-in, so nothing was connected."
                    : "{$this->label()} did not complete the sign-in".($detail !== '' ? ": {$detail}" : '.'),
                reason: 'oauth_cancelled',
            );
        }

        $code = $callback['code'] ?? null;

        if (! is_string($code) || $code === '') {
            throw new InvalidInput("{$this->label()} sent no authorization code. Try connecting again.", reason: 'oauth_failed');
        }

        $params = [
            'grant_type' => 'authorization_code',
            'code' => $code,
            'redirect_uri' => $attempt->redirectUri,
        ];

        if ($this->pkce) {
            $params['code_verifier'] = (string) ($attempt->pending['code_verifier'] ?? '');
        }

        $payload = $this->afterExchange($this->requestToken($attempt->app, $params, connecting: true), $attempt->app);
        $tokens = $this->tokenSet($payload);

        return $this->accounts($tokens, $this->grantedScopes($payload), $attempt->app);
    }

    public function refresh(ChannelContext $ctx): TokenSet
    {
        $refreshToken = $ctx->tokens->refreshToken;

        if ($refreshToken === null || $refreshToken === '') {
            throw new AuthExpired("The {$this->label()} connection has expired. Reconnect the channel.", 'token_expired');
        }

        $payload = $this->requestToken($ctx->app, [
            'grant_type' => 'refresh_token',
            'refresh_token' => $refreshToken,
        ], connecting: false);

        return $this->tokenSet($payload, $ctx->tokens);
    }

    public function revoke(ChannelContext $ctx): void
    {
        // Most platforms have no revoke endpoint; those that do override this.
    }

    /**
     * The S256 challenge for a PKCE verifier (RFC 7636 section 4.2).
     */
    public static function pkceChallenge(string $verifier): string
    {
        return rtrim(strtr(base64_encode(hash('sha256', $verifier, true)), '+/', '-_'), '=');
    }

    /**
     * Extra parameters for the authorize URL. A null value removes that
     * parameter from the query.
     *
     * @return array<string, string|null>
     */
    protected function authorizeParams(ConnectAttempt $attempt): array
    {
        return [];
    }

    /**
     * Change the token response right after the code exchange (Meta swaps
     * the short-lived token for a long-lived one here).
     *
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    protected function afterExchange(array $payload, AppCredentials $app): array
    {
        return $payload;
    }

    /**
     * The accounts a fresh token gives access to. One by default; platforms
     * where a login holds several (blogs, Pages) return them all.
     *
     * @param  list<string>  $scopes
     * @return list<ConnectedAccount>
     */
    protected function accounts(TokenSet $tokens, array $scopes, AppCredentials $app): array
    {
        return [new ConnectedAccount($this->profile((string) $tokens->accessToken, $app), $tokens, $this->kind, $scopes)];
    }

    protected function http(string $url): PendingRequest
    {
        return PlatformHttp::client();
    }

    protected function definition(): ConnectorDefinition
    {
        return $this->catalog->get($this->platform())
            ?? throw new \LogicException("Connector [{$this->platform()}] is missing from the catalog.");
    }

    protected function label(): string
    {
        return $this->definition()->name;
    }

    protected function accessToken(ChannelContext $ctx): string
    {
        $token = $ctx->tokens->accessToken;

        if ($token === null || $token === '') {
            throw new AuthExpired("The {$this->label()} connection is missing its token. Reconnect the channel.", 'token_missing');
        }

        return $token;
    }

    /**
     * GET a JSON resource with a bearer token.
     *
     * @param  array<string, mixed>  $query
     * @return array<string, mixed>
     *
     * @throws ConnectorException
     */
    protected function getJson(string $url, string $accessToken, array $query = []): array
    {
        $response = PlatformHttp::send(
            $this->label(),
            fn () => $this->http($url)->withToken($accessToken)->get($url, $query),
        );

        if ($response->failed()) {
            throw PlatformHttp::failure($this->label(), $response, $this->errorDetail($response->json() ?? []));
        }

        return (array) ($response->json() ?? []);
    }

    /**
     * Call the token endpoint.
     *
     * @param  array<string, string>  $params
     * @return array<string, mixed>
     *
     * @throws ConnectorException
     */
    protected function requestToken(AppCredentials $app, array $params, bool $connecting): array
    {
        $url = $this->tokenUrl($app);
        $clientId = $app->require($this->clientIdField);
        $clientSecret = $app->require($this->clientSecretField);

        $request = $this->http($url)->asForm();

        if ($this->basicAuth) {
            $request = $request->withBasicAuth($clientId, $clientSecret);
        } else {
            $params[$this->clientIdParam] = $clientId;
            $params['client_secret'] = $clientSecret;
        }

        $response = PlatformHttp::send($this->label(), fn () => $request->post($url, $params));
        $body = $this->tokenBody((array) ($response->json() ?? []));

        if ($response->successful() && is_string($body['access_token'] ?? null) && $body['access_token'] !== '') {
            return $body;
        }

        throw $this->tokenFailure($response, $body, $connecting);
    }

    /**
     * Bring a token response into the standard shape, for platforms that
     * wrap it.
     *
     * @param  array<string, mixed>  $body
     * @return array<string, mixed>
     */
    protected function tokenBody(array $body): array
    {
        return $body;
    }

    /**
     * Classify a token endpoint failure. Only an answer that clearly says
     * the grant is dead expires a channel; anything unclear is temporary.
     *
     * @param  array<string, mixed>  $body
     */
    protected function tokenFailure(Response $response, array $body, bool $connecting): ConnectorException
    {
        $status = $response->status();
        $error = is_string($body['error'] ?? null) ? $body['error'] : (string) ($body['error']['type'] ?? $body['error']['code'] ?? '');
        $detail = $this->errorDetail($body);

        if ($status === 429) {
            return new RateLimited("{$this->label()} is limiting requests. Try again later.", PlatformHttp::retryAfter($response));
        }

        if ($status >= 500) {
            return new TransientError("{$this->label()} is having problems (HTTP {$status}). Try again in a moment.", $status);
        }

        if (in_array($error, ['invalid_client', 'unauthorized_client'], true)) {
            return new AppCredentialsError("{$this->label()} rejected Zenister's app credentials. This is on our side; an administrator has to fix the connector setup.", $status);
        }

        if ($connecting) {
            return new InvalidInput(
                "{$this->label()} did not accept the sign-in".($detail !== '' ? ": {$detail}" : '').'. Try connecting again.',
                reason: 'oauth_failed',
            );
        }

        if (in_array($error, ['invalid_grant', 'invalid_token', 'expired_token', 'invalid_refresh_token'], true)) {
            return new AuthExpired("{$this->label()} access expired or was revoked. Reconnect the channel.", 'token_revoked', $status);
        }

        return new TransientError("{$this->label()} could not refresh the connection (".($error !== '' ? $error : "HTTP {$status}").'). It will be retried.', $status);
    }

    /**
     * The platform's own description of an error, shortened.
     *
     * @param  array<string, mixed>  $body
     */
    protected function errorDetail(array $body): string
    {
        $detail = $body['error_description']
            ?? (is_array($body['error'] ?? null) ? ($body['error']['message'] ?? null) : null)
            ?? $body['message']
            ?? $body['detail']
            ?? (is_string($body['error'] ?? null) ? $body['error'] : null);

        return is_string($detail) ? PlatformHttp::clip($detail) : '';
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    protected function tokenSet(array $payload, ?TokenSet $previous = null): TokenSet
    {
        $now = CarbonImmutable::now();
        $expiresIn = $payload['expires_in'] ?? null;
        $refreshExpiresIn = $payload['refresh_token_expires_in'] ?? $payload['refresh_expires_in'] ?? null;
        $refreshToken = is_string($payload['refresh_token'] ?? null) && $payload['refresh_token'] !== ''
            ? $payload['refresh_token']
            : $previous?->refreshToken;

        return new TokenSet(
            accessToken: (string) $payload['access_token'],
            refreshToken: $refreshToken,
            expiresAt: is_numeric($expiresIn) ? $now->addSeconds((int) $expiresIn) : null,
            refreshExpiresAt: is_numeric($refreshExpiresIn) ? $now->addSeconds((int) $refreshExpiresIn) : $previous?->refreshExpiresAt,
            extra: $previous->extra ?? [],
            refreshable: $refreshToken !== null,
        );
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return list<string>
     */
    protected function grantedScopes(array $payload): array
    {
        $scope = $payload['scope'] ?? $payload['permissions'] ?? null;

        if (is_array($scope)) {
            return array_values(array_filter(array_map('strval', $scope)));
        }

        return is_string($scope) ? array_values(array_filter(preg_split('/[\s,]+/', $scope) ?: [])) : [];
    }
}
