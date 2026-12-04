<?php

namespace App\Connectors\TikTok;

use App\Connectors\Exceptions\AuthExpired;
use App\Connectors\Exceptions\PermanentError;
use App\Connectors\Exceptions\RateLimited;
use App\Connectors\Manifest\MetricsProfile;
use App\Connectors\Metrics\MetricsReader;
use App\Connectors\Runtime\ChannelContext;
use App\Connectors\Runtime\ChannelMetrics;
use App\Connectors\Runtime\MetricSet;
use App\Connectors\Runtime\PlatformHttp;
use Carbon\CarbonImmutable;
use Illuminate\Http\Client\Response;

/**
 * TikTok insights (Display API, `user.info.stats` and `video.list`).
 *
 * Channel: the follower count. Posts: views, likes, comments and shares
 * per video. TikTok gives no numbers per day, no reach and no clicks: the
 * channel's daily numbers are what its posts gained.
 */
final class TikTokMetrics extends MetricsReader
{
    private const API = 'https://open.tiktokapis.com/v2';

    protected function label(): string
    {
        return 'TikTok';
    }

    public function metrics(): MetricsProfile
    {
        return new MetricsProfile(
            channel: ['followers'],
            post: ['impressions', 'engagement', 'video_views'],
            postBatch: 20,
            postLimit: 100,
            notes: [
                'impressions' => 'Video views.',
                'reach' => 'TikTok does not report reach.',
                'clicks' => 'TikTok does not report link clicks.',
            ],
        );
    }

    public function channelMetrics(ChannelContext $ctx, CarbonImmutable $from, CarbonImmutable $to): ChannelMetrics
    {
        $url = self::API.'/user/info/';
        $token = $this->token($ctx);

        $response = PlatformHttp::send($this->label(), fn () => $this->http($url)->withToken($token)->get($url, ['fields' => 'follower_count,likes_count,video_count']));

        return new ChannelMetrics(self::int($this->data($response)['user']['follower_count'] ?? null));
    }

    public function postMetrics(ChannelContext $ctx, array $externalIds): array
    {
        // A post that never became public keeps TikTok's publish ID, which has no numbers.
        $ids = array_values(array_filter($externalIds, fn (string $id) => preg_match('/^\d{5,25}$/', $id) === 1));

        if ($ids === []) {
            return [];
        }

        $url = self::API.'/video/query/?fields=id,view_count,like_count,comment_count,share_count';
        $token = $this->token($ctx);

        $response = PlatformHttp::send($this->label(), fn () => $this->http($url)->withToken($token)->asJson()->post($url, ['filters' => ['video_ids' => $ids]]));
        $metrics = [];

        foreach ((array) ($this->data($response)['videos'] ?? []) as $video) {
            $views = self::int($video['view_count'] ?? null);

            $metrics[(string) ($video['id'] ?? '')] = MetricSet::of(
                impressions: $views,
                parts: [
                    'likes' => self::int($video['like_count'] ?? null),
                    'comments' => self::int($video['comment_count'] ?? null),
                    'shares' => self::int($video['share_count'] ?? null),
                ],
                videoViews: $views,
            );
        }

        return $metrics;
    }

    /**
     * The `data` of a TikTok answer. TikTok reports refusals in the body
     * (`error.code`), sometimes with HTTP 200.
     *
     * @return array<string, mixed>
     */
    private function data(Response $response): array
    {
        $code = (string) ($response->json('error.code') ?? '');

        if ($response->failed() || ($code !== '' && $code !== 'ok')) {
            throw match (true) {
                $code === 'access_token_invalid' => new AuthExpired('TikTok no longer accepts this connection. Reconnect the channel.', 'token_revoked', $response->status()),
                $code === 'scope_not_authorized' => new PermanentError('TikTok was not given permission to read this account\'s numbers. Reconnect the channel and allow everything it asks for.', 'permission_missing', $response->status()),
                $code === 'rate_limit_exceeded' => new RateLimited('TikTok is limiting requests. Try again later.', PlatformHttp::retryAfter($response), $response->status()),
                default => $this->failure($response),
            };
        }

        // Video IDs do not fit a float: decode big numbers as strings.
        $decoded = json_decode($response->body(), true, 512, JSON_BIGINT_AS_STRING);

        return is_array($decoded) && is_array($decoded['data'] ?? null) ? $decoded['data'] : [];
    }
}
