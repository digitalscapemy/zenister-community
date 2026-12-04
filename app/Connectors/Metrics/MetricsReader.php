<?php

namespace App\Connectors\Metrics;

use App\Connectors\Contracts\MetricsSource;
use App\Connectors\Exceptions\AuthExpired;
use App\Connectors\Exceptions\PermanentError;
use App\Connectors\Exceptions\RateLimited;
use App\Connectors\Runtime\ChannelContext;
use App\Connectors\Runtime\ConnectorException;
use App\Connectors\Runtime\PlatformHttp;
use App\Models\Channel;
use Carbon\CarbonImmutable;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Throwable;

/**
 * What the per-platform metrics classes share: a bearer GET/POST that turns
 * a refusal into a typed ConnectorException, and helpers that keep "not
 * reported" as null.
 *
 * Each platform's class sits in its connector's folder
 * (App\Connectors\Facebook\FacebookMetrics, ...) and is looked up through
 * App\Insights\MetricsSources.
 */
abstract class MetricsReader implements MetricsSource
{
    /** The platform's name, as used in messages. */
    abstract protected function label(): string;

    public function supportsChannel(Channel $channel): bool
    {
        return true;
    }

    /**
     * @throws AuthExpired when the channel has no token to send.
     */
    protected function token(ChannelContext $ctx): string
    {
        $token = $ctx->tokens->accessToken;

        if ($token === null || $token === '') {
            throw new AuthExpired("The {$this->label()} connection is missing its token. Reconnect the channel.", 'token_missing');
        }

        return $token;
    }

    /**
     * The client for a call. Platforms whose host the user named override
     * this with `PlatformHttp::userHost()`.
     */
    protected function http(string $url): PendingRequest
    {
        return PlatformHttp::client();
    }

    /**
     * GET JSON with the channel's token.
     *
     * @param  array<string, mixed>  $query
     * @param  array<string, string>  $headers
     * @return array<string, mixed>
     *
     * @throws ConnectorException
     */
    protected function get(ChannelContext $ctx, string $url, array $query = [], array $headers = []): array
    {
        $token = $this->token($ctx);

        // An empty query would wipe the one a Rest.li address already carries.
        $response = PlatformHttp::send($this->label(), function () use ($url, $token, $headers, $query) {
            $request = $this->http($url)->withToken($token)->withHeaders($headers);

            return $query === [] ? $request->get($url) : $request->get($url, $query);
        });

        if ($response->failed()) {
            throw $this->failure($response);
        }

        return (array) ($response->json() ?? []);
    }

    /**
     * A failed response as a typed failure. A plain 403 means the token
     * may not read insights: the channel has to be connected again with
     * that permission, which is not the same as a dead token.
     */
    protected function failure(Response $response): ConnectorException
    {
        $status = $response->status();
        $reason = (string) ($response->json('error.errors.0.reason') ?? '');

        // Google reports a used up quota as 403.
        if (in_array($reason, ['quotaExceeded', 'dailyLimitExceeded', 'rateLimitExceeded', 'userRateLimitExceeded'], true)) {
            return new RateLimited("{$this->label()} is limiting requests. Try again later.", PlatformHttp::retryAfter($response) ?? 3600, $status);
        }

        if ($status === 403) {
            return new PermanentError("{$this->label()} did not allow reading insights for this account. Reconnect the channel and allow everything it asks for.", 'permission_missing', 403);
        }

        return PlatformHttp::failure($this->label(), $response);
    }

    /**
     * A number from a platform's answer, or null when it is not there.
     * Platforms send counts as numbers and as strings.
     */
    protected static function int(mixed $value): ?int
    {
        return is_int($value) || (is_string($value) && preg_match('/^-?\d+$/', $value) === 1) || is_float($value)
            ? (int) $value
            : null;
    }

    /**
     * The day a Meta "day" value belongs to. Meta stamps each value with
     * the moment its day ENDED (`end_time`), so the day is the one before.
     */
    protected static function metaDay(mixed $endTime): ?string
    {
        if (! is_string($endTime) || $endTime === '') {
            return null;
        }

        try {
            return CarbonImmutable::parse($endTime)->utc()->subDay()->format('Y-m-d');
        } catch (Throwable) {
            return null;
        }
    }

    /**
     * Every day from `$from` to `$to` (both included) as `Y-m-d`.
     *
     * @return list<string>
     */
    protected static function dayKeys(CarbonImmutable $from, CarbonImmutable $to): array
    {
        $days = [];

        for ($day = $from->startOfDay(); $day->lessThanOrEqualTo($to); $day = $day->addDay()) {
            $days[] = $day->format('Y-m-d');
        }

        return $days;
    }

    /**
     * The sum of the numbers that are there; null when none is.
     */
    protected static function sum(?int ...$values): ?int
    {
        $known = array_filter($values, fn (?int $value) => $value !== null);

        return $known === [] ? null : (int) array_sum($known);
    }
}
