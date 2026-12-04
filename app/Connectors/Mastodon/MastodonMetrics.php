<?php

namespace App\Connectors\Mastodon;

use App\Connectors\Exceptions\PermanentError;
use App\Connectors\Manifest\MetricsProfile;
use App\Connectors\Metrics\MetricsReader;
use App\Connectors\Runtime\ChannelContext;
use App\Connectors\Runtime\ChannelMetrics;
use App\Connectors\Runtime\MetricSet;
use App\Connectors\Runtime\PlatformHttp;
use Carbon\CarbonImmutable;
use Illuminate\Http\Client\PendingRequest;

/**
 * Mastodon insights: the public counts (`read:accounts`, `read:statuses`).
 *
 * Channel: the follower count. Posts: favourites, boosts and replies.
 * Mastodon has no impressions, reach or clicks, and nothing per day: the
 * channel's daily engagement is what its posts gained.
 */
final class MastodonMetrics extends MetricsReader
{
    protected function label(): string
    {
        return 'Mastodon';
    }

    public function metrics(): MetricsProfile
    {
        return new MetricsProfile(
            channel: ['followers'],
            post: ['engagement'],
            postBatch: 1,
            postLimit: 50,
            notes: [
                'impressions' => 'Mastodon does not report impressions.',
                'reach' => 'Mastodon does not report reach.',
                'clicks' => 'Mastodon does not report link clicks.',
            ],
        );
    }

    public function channelMetrics(ChannelContext $ctx, CarbonImmutable $from, CarbonImmutable $to): ChannelMetrics
    {
        $me = $this->get($ctx, $this->base($ctx).'/api/v1/accounts/verify_credentials');

        return new ChannelMetrics(self::int($me['followers_count'] ?? null));
    }

    public function postMetrics(ChannelContext $ctx, array $externalIds): array
    {
        $metrics = [];

        foreach ($externalIds as $id) {
            try {
                $status = $this->get($ctx, $this->base($ctx).'/api/v1/statuses/'.rawurlencode($id));
            } catch (PermanentError $e) {
                // Deleted on the server: nothing to report for it.
                if ($e->httpStatus === 404) {
                    continue;
                }

                throw $e;
            }

            $metrics[$id] = MetricSet::of(parts: [
                'likes' => self::int($status['favourites_count'] ?? null),
                'comments' => self::int($status['replies_count'] ?? null),
                'shares' => self::int($status['reblogs_count'] ?? null),
            ]);
        }

        return $metrics;
    }

    /**
     * Every call goes to a server the user named: SSRF-checked and pinned.
     */
    protected function http(string $url): PendingRequest
    {
        return PlatformHttp::userHost($url, 'instance');
    }

    private function base(ChannelContext $ctx): string
    {
        return 'https://'.$ctx->app->require('instance_host');
    }
}
