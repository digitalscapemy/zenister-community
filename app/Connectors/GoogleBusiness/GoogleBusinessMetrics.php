<?php

namespace App\Connectors\GoogleBusiness;

use App\Connectors\Manifest\MetricsProfile;
use App\Connectors\Metrics\MetricsReader;
use App\Connectors\Runtime\ChannelContext;
use App\Connectors\Runtime\ChannelMetrics;
use App\Connectors\Runtime\MetricSet;
use Carbon\CarbonImmutable;

/**
 * Google Business Profile insights (Business Profile Performance API,
 * `business.manage`).
 *
 * Channel, per day: how often the profile was shown on Search and Maps
 * (impressions), website clicks (clicks), and website clicks, calls and
 * direction requests together (engagement). A location has no followers
 * and no reach, and Google reports nothing per post.
 */
final class GoogleBusinessMetrics extends MetricsReader
{
    private const API = 'https://businessprofileperformance.googleapis.com/v1';

    private const IMPRESSIONS = [
        'BUSINESS_IMPRESSIONS_DESKTOP_MAPS',
        'BUSINESS_IMPRESSIONS_DESKTOP_SEARCH',
        'BUSINESS_IMPRESSIONS_MOBILE_MAPS',
        'BUSINESS_IMPRESSIONS_MOBILE_SEARCH',
    ];

    private const ACTIONS = [
        'WEBSITE_CLICKS' => 'website_clicks',
        'CALL_CLICKS' => 'calls',
        'BUSINESS_DIRECTION_REQUESTS' => 'directions',
    ];

    protected function label(): string
    {
        return 'Google Business';
    }

    public function metrics(): MetricsProfile
    {
        return new MetricsProfile(
            channel: ['impressions', 'engagement', 'clicks'],
            post: [],
            historyDays: 540,
            maxRangeDays: 90,
            // Google publishes a day several days later.
            correctionDays: 5,
            postLimit: 0,
            notes: [
                'impressions' => 'Times the profile was shown on Search and Maps.',
                'reach' => 'Google does not report reach.',
                'engagement' => 'Website clicks, calls and direction requests.',
                'clicks' => 'Website clicks.',
                'followers' => 'A location has no followers.',
            ],
        );
    }

    public function channelMetrics(ChannelContext $ctx, CarbonImmutable $from, CarbonImmutable $to): ChannelMetrics
    {
        $location = (string) $ctx->meta('location', '');
        $location = preg_match('~^locations/[\w-]+$~', $location) === 1 ? $location : 'locations/'.rawurlencode((string) $ctx->channel->external_id);

        // The same parameter repeated, which an array would turn into `dailyMetrics[0]=`.
        $query = implode('&', array_map(fn (string $metric) => "dailyMetrics={$metric}", [...self::IMPRESSIONS, ...array_keys(self::ACTIONS)]))
            .'&'.http_build_query([
                'dailyRange.start_date.year' => $from->year,
                'dailyRange.start_date.month' => $from->month,
                'dailyRange.start_date.day' => $from->day,
                'dailyRange.end_date.year' => $to->year,
                'dailyRange.end_date.month' => $to->month,
                'dailyRange.end_date.day' => $to->day,
            ]);

        $answer = $this->get($ctx, self::API."/{$location}:fetchMultiDailyMetricsTimeSeries?{$query}");
        $values = [];

        foreach ((array) ($answer['multiDailyMetricTimeSeries'] ?? []) as $group) {
            foreach ((array) ($group['dailyMetricTimeSeries'] ?? []) as $series) {
                $metric = (string) ($series['dailyMetric'] ?? '');

                foreach ((array) ($series['timeSeries']['datedValues'] ?? []) as $point) {
                    $date = (array) ($point['date'] ?? []);

                    if (! isset($date['year'], $date['month'], $date['day'])) {
                        continue;
                    }

                    // Google leaves `value` out for a day it has nothing for yet.
                    $values[sprintf('%04d-%02d-%02d', $date['year'], $date['month'], $date['day'])][$metric] = self::int($point['value'] ?? null);
                }
            }
        }

        $days = [];

        foreach ($values as $day => $set) {
            $actions = [];

            foreach (self::ACTIONS as $metric => $name) {
                $actions[$name] = $set[$metric] ?? null;
            }

            $metrics = MetricSet::of(
                impressions: self::sum(...array_map(fn (string $metric) => $set[$metric] ?? null, self::IMPRESSIONS)),
                clicks: $actions['website_clicks'],
                parts: $actions,
            );

            if (! $metrics->isEmpty()) {
                $days[$day] = $metrics;
            }
        }

        return new ChannelMetrics(null, $days);
    }

    public function postMetrics(ChannelContext $ctx, array $externalIds): array
    {
        return [];
    }
}
