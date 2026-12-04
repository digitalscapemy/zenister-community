<?php

namespace App\Connectors\YouTube;

use App\Connectors\Manifest\MetricsProfile;
use App\Connectors\Metrics\MetricsReader;
use App\Connectors\Runtime\ChannelContext;
use App\Connectors\Runtime\ChannelMetrics;
use App\Connectors\Runtime\MetricSet;
use Carbon\CarbonImmutable;

/**
 * YouTube insights: subscribers and video statistics from the Data API,
 * views, likes, comments and shares per day from the Analytics API
 * (`yt-analytics.readonly`).
 *
 * YouTube has no impressions or reach in these APIs that match the other
 * platforms: views are shown as impressions, and reach stays empty.
 * Analytics days are Pacific time days.
 */
final class YouTubeMetrics extends MetricsReader
{
    private const API = 'https://www.googleapis.com/youtube/v3';

    private const ANALYTICS = 'https://youtubeanalytics.googleapis.com/v2/reports';

    protected function label(): string
    {
        return 'YouTube';
    }

    public function metrics(): MetricsProfile
    {
        return new MetricsProfile(
            channel: ['impressions', 'engagement', 'followers'],
            post: ['impressions', 'engagement', 'video_views'],
            historyDays: 365,
            maxRangeDays: 180,
            // Analytics is two to three days behind.
            correctionDays: 4,
            postBatch: 50,
            postLimit: 200,
            notes: [
                'impressions' => 'Video views.',
                'reach' => 'YouTube does not report reach.',
                'clicks' => 'YouTube does not report link clicks.',
                'followers' => 'Subscribers.',
            ],
        );
    }

    public function channelMetrics(ChannelContext $ctx, CarbonImmutable $from, CarbonImmutable $to): ChannelMetrics
    {
        $id = (string) $ctx->channel->external_id;

        $channel = $this->get($ctx, self::API.'/channels', ['part' => 'statistics', 'id' => $id]);
        $statistics = (array) ($channel['items'][0]['statistics'] ?? []);

        $report = $this->get($ctx, self::ANALYTICS, [
            'ids' => "channel=={$id}",
            'startDate' => $from->format('Y-m-d'),
            'endDate' => $to->format('Y-m-d'),
            'metrics' => 'views,likes,comments,shares',
            'dimensions' => 'day',
            'sort' => 'day',
        ]);

        $columns = array_map(fn ($header) => (string) ($header['name'] ?? ''), (array) ($report['columnHeaders'] ?? []));
        $days = [];

        foreach ((array) ($report['rows'] ?? []) as $row) {
            $values = array_combine($columns, array_pad(array_slice((array) $row, 0, count($columns)), count($columns), null));
            $day = (string) ($values['day'] ?? '');

            if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $day) !== 1) {
                continue;
            }

            $views = self::int($values['views'] ?? null);

            $days[$day] = MetricSet::of(
                impressions: $views,
                parts: [
                    'likes' => self::int($values['likes'] ?? null),
                    'comments' => self::int($values['comments'] ?? null),
                    'shares' => self::int($values['shares'] ?? null),
                ],
                extra: ['video_views' => $views],
            );
        }

        return new ChannelMetrics(
            ($statistics['hiddenSubscriberCount'] ?? false) === true ? null : self::int($statistics['subscriberCount'] ?? null),
            $days,
        );
    }

    public function postMetrics(ChannelContext $ctx, array $externalIds): array
    {
        $videos = $this->get($ctx, self::API.'/videos', ['part' => 'statistics', 'id' => implode(',', $externalIds), 'maxResults' => 50]);
        $metrics = [];

        foreach ((array) ($videos['items'] ?? []) as $video) {
            $statistics = (array) ($video['statistics'] ?? []);
            $views = self::int($statistics['viewCount'] ?? null);

            $metrics[(string) ($video['id'] ?? '')] = MetricSet::of(
                impressions: $views,
                parts: [
                    'likes' => self::int($statistics['likeCount'] ?? null),
                    'comments' => self::int($statistics['commentCount'] ?? null),
                ],
                videoViews: $views,
            );
        }

        return $metrics;
    }
}
