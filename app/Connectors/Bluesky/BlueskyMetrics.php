<?php

namespace App\Connectors\Bluesky;

use App\Connectors\Exceptions\AuthExpired;
use App\Connectors\Manifest\MetricsProfile;
use App\Connectors\Metrics\MetricsReader;
use App\Connectors\Runtime\ChannelContext;
use App\Connectors\Runtime\ChannelMetrics;
use App\Connectors\Runtime\ConnectorException;
use App\Connectors\Runtime\MetricSet;
use App\Connectors\Runtime\PlatformHttp;
use Carbon\CarbonImmutable;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;

/**
 * Bluesky insights: the public counts.
 *
 * Channel: the follower count. Posts: likes, reposts, quotes and replies.
 * Bluesky has no impressions, reach or clicks, and nothing per day: the
 * channel's daily engagement is what its posts gained.
 */
final class BlueskyMetrics extends MetricsReader
{
    protected function label(): string
    {
        return 'Bluesky';
    }

    public function metrics(): MetricsProfile
    {
        return new MetricsProfile(
            channel: ['followers'],
            post: ['engagement'],
            postBatch: 25,
            postLimit: 200,
            notes: [
                'impressions' => 'Bluesky does not report impressions.',
                'reach' => 'Bluesky does not report reach.',
                'clicks' => 'Bluesky does not report link clicks.',
            ],
        );
    }

    public function channelMetrics(ChannelContext $ctx, CarbonImmutable $from, CarbonImmutable $to): ChannelMetrics
    {
        $profile = $this->get($ctx, $this->service($ctx).'/xrpc/app.bsky.actor.getProfile', ['actor' => (string) $ctx->channel->external_id]);

        return new ChannelMetrics(self::int($profile['followersCount'] ?? null));
    }

    public function postMetrics(ChannelContext $ctx, array $externalIds): array
    {
        $uris = array_values(array_filter($externalIds, fn (string $uri) => str_starts_with($uri, 'at://')));

        if ($uris === []) {
            return [];
        }

        // AT Protocol wants a list as the same name repeated, not `uris[0]=`.
        $query = implode('&', array_map(fn (string $uri) => 'uris='.rawurlencode($uri), $uris));
        $posts = $this->get($ctx, $this->service($ctx).'/xrpc/app.bsky.feed.getPosts?'.$query);
        $metrics = [];

        foreach ((array) ($posts['posts'] ?? []) as $post) {
            $metrics[(string) ($post['uri'] ?? '')] = MetricSet::of(parts: [
                'likes' => self::int($post['likeCount'] ?? null),
                'comments' => self::int($post['replyCount'] ?? null),
                'shares' => self::sum(self::int($post['repostCount'] ?? null), self::int($post['quoteCount'] ?? null)),
            ]);
        }

        return $metrics;
    }

    /**
     * The account's server is one the user named: SSRF-checked and pinned.
     */
    protected function http(string $url): PendingRequest
    {
        return PlatformHttp::userHost($url);
    }

    protected function failure(Response $response): ConnectorException
    {
        if (in_array((string) $response->json('error', ''), ['ExpiredToken', 'InvalidToken', 'AccountDeactivated', 'AccountTakedown', 'AuthMissing'], true)) {
            return new AuthExpired('The Bluesky session has expired or the app password was removed. Reconnect the channel.', 'token_revoked', $response->status());
        }

        return parent::failure($response);
    }

    private function service(ChannelContext $ctx): string
    {
        return (string) $ctx->meta('service', $ctx->app->get('service_url') ?? BlueskyConnector::DEFAULT_SERVICE);
    }
}
