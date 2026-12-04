<?php

namespace App\Connectors\Facebook;

use App\Connectors\Exceptions\PermanentError;
use App\Connectors\Exceptions\TransientError;
use App\Connectors\Runtime\ConnectorException;
use App\Connectors\Manifest\MetricsProfile;
use App\Connectors\Metrics\MetricsReader;
use App\Connectors\OAuth\MetaGraph;
use App\Connectors\Runtime\ChannelContext;
use App\Connectors\Runtime\ChannelMetrics;
use App\Connectors\Runtime\MetricSet;
use Carbon\CarbonImmutable;

/**
 * Facebook Page insights (Graph API, `read_insights`).
 *
 * Channel: followers from the Page itself; views, viewers and post
 * engagements per day from `/{page}/insights`. Posts: reactions, comments
 * and shares from the post, views, viewers and clicks from its insights.
 *
 * Facebook counts a day in Pacific time. Its days are stored under the
 * same calendar date in the workspace's timezone.
 */
final class FacebookMetrics extends MetricsReader
{
    private const GRAPH = 'https://graph.facebook.com';

    /** Views replaced impressions in the Graph API; unique viewers are the reach. */
    private const PAGE_METRICS = ['page_media_view' => 'impressions', 'page_total_media_view_unique' => 'reach', 'page_post_engagements' => 'engagement'];

    private const POST_BASE_FIELDS = 'shares,reactions.summary(total_count).limit(0),comments.summary(total_count).limit(0)';

    private const POST_FIELDS = self::POST_BASE_FIELDS.',insights.metric(post_media_view,post_total_media_view_unique,post_clicks)';

    protected function label(): string
    {
        return 'Facebook';
    }

    public function metrics(): MetricsProfile
    {
        return new MetricsProfile(
            channel: ['impressions', 'reach', 'engagement', 'followers'],
            post: ['impressions', 'reach', 'engagement', 'clicks'],
            historyDays: 730,
            maxRangeDays: 90,
            correctionDays: 3,
            postBatch: 25,
            postLimit: 200,
            notes: [
                'impressions' => 'Views of the Page\'s content.',
                'clicks' => 'Facebook reports clicks per post, so the channel total is the sum of what its posts gained.',
            ],
        );
    }

    public function channelMetrics(ChannelContext $ctx, CarbonImmutable $from, CarbonImmutable $to): ChannelMetrics
    {
        $page = $this->graph($ctx, (string) $ctx->channel->external_id, ['fields' => 'followers_count,fan_count']);

        $insights = $this->graph($ctx, $ctx->channel->external_id.'/insights', [
            'metric' => implode(',', array_keys(self::PAGE_METRICS)),
            'period' => 'day',
            'since' => $from->format('Y-m-d'),
            // `until` is not included, and a day is stamped with its end.
            'until' => $to->addDays(2)->format('Y-m-d'),
        ]);

        $wanted = array_flip(self::dayKeys($from, $to));
        $values = [];

        foreach ((array) ($insights['data'] ?? []) as $series) {
            $metric = self::PAGE_METRICS[(string) ($series['name'] ?? '')] ?? null;

            if ($metric === null || ($series['period'] ?? 'day') !== 'day') {
                continue;
            }

            foreach ((array) ($series['values'] ?? []) as $point) {
                $day = self::metaDay($point['end_time'] ?? null);

                if ($day !== null && isset($wanted[$day])) {
                    $values[$day][$metric] = self::int($point['value'] ?? null);
                }
            }
        }

        $days = [];

        foreach ($values as $day => $set) {
            $days[$day] = new MetricSet(
                impressions: $set['impressions'] ?? null,
                reach: $set['reach'] ?? null,
                engagement: $set['engagement'] ?? null,
            );
        }

        return new ChannelMetrics(self::int($page['followers_count'] ?? null) ?? self::int($page['fan_count'] ?? null), $days);
    }

    public function postMetrics(ChannelContext $ctx, array $externalIds): array
    {
        $metrics = [];

        // One call per post: Graph API v26 removed the `ids` parameter that read many at once.
        foreach ($externalIds as $id) {
            $post = $this->post($ctx, $id, count($externalIds) === 1);

            if ($post === null) {
                continue;
            }

            $insights = [];

            foreach ((array) ($post['insights']['data'] ?? []) as $series) {
                $insights[(string) ($series['name'] ?? '')] = self::int($series['values'][0]['value'] ?? null);
            }

            $metrics[$id] = MetricSet::of(
                impressions: $insights['post_media_view'] ?? null,
                reach: $insights['post_total_media_view_unique'] ?? null,
                clicks: $insights['post_clicks'] ?? null,
                parts: [
                    'likes' => self::int($post['reactions']['summary']['total_count'] ?? null),
                    'comments' => self::int($post['comments']['summary']['total_count'] ?? null),
                    'shares' => self::int($post['shares']['count'] ?? null),
                ],
            );
        }

        return $metrics;
    }

    /**
     * One post with its insights. A 5xx on the insights is retried without
     * them, so reactions, comments and shares still arrive. A post Facebook
     * no longer knows is left out, unless it was asked for alone: the sync
     * then decides what to do with the refusal.
     *
     * @return array<string, mixed>|null
     *
     * @throws ConnectorException
     */
    private function post(ChannelContext $ctx, string $id, bool $alone): ?array
    {
        try {
            try {
                return $this->graph($ctx, $id, ['fields' => self::POST_FIELDS]);
            } catch (TransientError $e) {
                if (($e->httpStatus ?? 0) < 500) {
                    throw $e;
                }

                report($e);

                return $this->graph($ctx, $id, ['fields' => self::POST_BASE_FIELDS]);
            }
        } catch (PermanentError $e) {
            if ($alone || $e->reason === 'permission_missing') {
                throw $e;
            }

            return null;
        }
    }

    /**
     * @param  array<string, mixed>  $query
     * @return array<string, mixed>
     */
    private function graph(ChannelContext $ctx, string $path, array $query): array
    {
        $url = self::GRAPH.'/'.($ctx->app->apiVersion ?? FacebookConnector::DEFAULT_API_VERSION).'/'.ltrim($path, '/');

        return MetaGraph::get($this->label(), $url, $this->token($ctx), $query, $ctx->app->get('app_secret'));
    }
}
