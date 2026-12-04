<?php

namespace App\Connectors\Instagram;

use App\Connectors\Manifest\MetricsProfile;
use App\Connectors\Metrics\MetricsReader;
use App\Connectors\OAuth\MetaGraph;
use App\Connectors\Runtime\ChannelContext;
use App\Connectors\Runtime\ChannelMetrics;
use App\Connectors\Runtime\MetricSet;
use Carbon\CarbonImmutable;

/**
 * Instagram insights (Instagram Login, `instagram_business_manage_insights`).
 *
 * Channel: followers from the account; reach per day as a time series.
 * Views, interactions and link taps only come as a total for a period, so
 * they are asked for one day at a time, for the newest days only: older
 * days of a first sync have reach alone.
 * Posts: views, reach, likes, comments, shares and saves per media.
 */
final class InstagramMetrics extends MetricsReader
{
    private const GRAPH = 'https://graph.instagram.com';

    /** Days that get the one-call-per-day totals in a single sync. */
    private const TOTAL_DAYS = 7;

    protected function label(): string
    {
        return 'Instagram';
    }

    public function metrics(): MetricsProfile
    {
        return new MetricsProfile(
            channel: ['impressions', 'reach', 'engagement', 'clicks', 'followers'],
            post: ['impressions', 'reach', 'engagement'],
            historyDays: 90,
            maxRangeDays: 30,
            correctionDays: 2,
            postBatch: 1,
            postLimit: 50,
            notes: [
                'impressions' => 'Views of posts, reels and stories.',
                'clicks' => 'Taps on the links in the profile.',
            ],
        );
    }

    public function channelMetrics(ChannelContext $ctx, CarbonImmutable $from, CarbonImmutable $to): ChannelMetrics
    {
        $me = $this->graph($ctx, 'me', ['fields' => 'followers_count']);
        $id = (string) $ctx->channel->external_id;

        $reach = $this->graph($ctx, "{$id}/insights", [
            'metric' => 'reach',
            'period' => 'day',
            'since' => $from->getTimestamp(),
            'until' => $to->addDay()->getTimestamp(),
        ]);

        $wanted = array_flip(self::dayKeys($from, $to));
        $values = [];

        foreach ((array) ($reach['data'][0]['values'] ?? []) as $point) {
            $day = self::metaDay($point['end_time'] ?? null);

            if ($day !== null && isset($wanted[$day])) {
                $values[$day]['reach'] = self::int($point['value'] ?? null);
            }
        }

        $first = $to->subDays(self::TOTAL_DAYS - 1);

        for ($day = $first->lessThan($from) ? $from : $first; $day->lessThanOrEqualTo($to); $day = $day->addDay()) {
            $totals = $this->graph($ctx, "{$id}/insights", [
                'metric' => 'views,total_interactions,profile_links_taps',
                'period' => 'day',
                'metric_type' => 'total_value',
                'since' => $day->getTimestamp(),
                'until' => $day->addDay()->getTimestamp(),
            ]);

            foreach ((array) ($totals['data'] ?? []) as $series) {
                $values[$day->format('Y-m-d')][(string) ($series['name'] ?? '')] = self::int($series['total_value']['value'] ?? null);
            }
        }

        $days = [];

        foreach ($values as $day => $set) {
            $days[$day] = new MetricSet(
                impressions: $set['views'] ?? null,
                reach: $set['reach'] ?? null,
                engagement: $set['total_interactions'] ?? null,
                clicks: $set['profile_links_taps'] ?? null,
            );
        }

        return new ChannelMetrics(self::int($me['followers_count'] ?? null), $days);
    }

    public function postMetrics(ChannelContext $ctx, array $externalIds): array
    {
        $metrics = [];

        foreach ($externalIds as $id) {
            $insights = $this->graph($ctx, "{$id}/insights", ['metric' => 'views,reach,likes,comments,shares,saved,total_interactions']);
            $values = [];

            foreach ((array) ($insights['data'] ?? []) as $series) {
                $values[(string) ($series['name'] ?? '')] = self::int($series['values'][0]['value'] ?? $series['total_value']['value'] ?? null);
            }

            $metrics[$id] = MetricSet::of(
                impressions: $values['views'] ?? null,
                reach: $values['reach'] ?? null,
                parts: [
                    'likes' => $values['likes'] ?? null,
                    'comments' => $values['comments'] ?? null,
                    'shares' => $values['shares'] ?? null,
                    'saves' => $values['saved'] ?? null,
                ],
                engagement: $values['total_interactions'] ?? null,
            );
        }

        return $metrics;
    }

    /**
     * @param  array<string, mixed>  $query
     * @return array<string, mixed>
     */
    private function graph(ChannelContext $ctx, string $path, array $query): array
    {
        $url = self::GRAPH.'/'.($ctx->app->apiVersion ?? InstagramConnector::DEFAULT_API_VERSION).'/'.$path;

        return MetaGraph::get($this->label(), $url, $this->token($ctx), $query);
    }
}
