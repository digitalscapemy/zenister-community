<?php

namespace App\Connectors\Pinterest;

use App\Connectors\Manifest\MetricsProfile;
use App\Connectors\Metrics\MetricsReader;
use App\Connectors\Runtime\ChannelContext;
use App\Connectors\Runtime\ChannelMetrics;
use App\Connectors\Runtime\MetricSet;
use Carbon\CarbonImmutable;

/**
 * Pinterest insights (API v5, `user_accounts:read` and `pins:read`).
 *
 * Channel: followers from the account; impressions, engagements, Pin
 * clicks, outbound clicks and saves per day from the account analytics.
 * Pins: the same from the Pin's analytics. Pinterest keeps 90 days, so a
 * Pin's totals are those of its last 90 days. There is no reach.
 */
final class PinterestMetrics extends MetricsReader
{
    private const API = 'https://api.pinterest.com/v5';

    private const METRICS = 'IMPRESSION,ENGAGEMENT,PIN_CLICK,OUTBOUND_CLICK,SAVE';

    /** Pinterest refuses a start date more than 90 days back. */
    private const WINDOW_DAYS = 89;

    protected function label(): string
    {
        return 'Pinterest';
    }

    public function metrics(): MetricsProfile
    {
        return new MetricsProfile(
            channel: ['impressions', 'engagement', 'clicks', 'followers'],
            post: ['impressions', 'engagement', 'clicks'],
            historyDays: self::WINDOW_DAYS,
            maxRangeDays: self::WINDOW_DAYS,
            correctionDays: 3,
            postBatch: 1,
            postLimit: 50,
            postWindowDays: self::WINDOW_DAYS,
            notes: [
                'reach' => 'Pinterest does not report reach.',
                'clicks' => 'Outbound clicks to the link of a Pin.',
                'engagement' => 'Pin clicks, saves and outbound clicks.',
            ],
        );
    }

    public function channelMetrics(ChannelContext $ctx, CarbonImmutable $from, CarbonImmutable $to): ChannelMetrics
    {
        $account = $this->get($ctx, self::API.'/user_account');

        $analytics = $this->get($ctx, self::API.'/user_account/analytics', [
            'start_date' => $from->format('Y-m-d'),
            'end_date' => $to->format('Y-m-d'),
            'metric_types' => self::METRICS,
        ]);

        $days = [];

        foreach ((array) ($analytics['all']['daily_metrics'] ?? []) as $entry) {
            $day = (string) ($entry['date'] ?? '');

            // Days Pinterest is still counting come without numbers.
            if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $day) !== 1 || ! in_array($entry['data_status'] ?? 'READY', ['READY', 'ESTIMATE'], true)) {
                continue;
            }

            $days[$day] = self::set((array) ($entry['metrics'] ?? []));
        }

        return new ChannelMetrics(self::int($account['follower_count'] ?? null), $days);
    }

    public function postMetrics(ChannelContext $ctx, array $externalIds): array
    {
        $today = CarbonImmutable::now('UTC');
        $metrics = [];

        foreach ($externalIds as $id) {
            $analytics = $this->get($ctx, self::API.'/pins/'.rawurlencode($id).'/analytics', [
                'start_date' => $today->subDays(self::WINDOW_DAYS)->format('Y-m-d'),
                'end_date' => $today->format('Y-m-d'),
                'metric_types' => 'IMPRESSION,PIN_CLICK,OUTBOUND_CLICK,SAVE',
                'app_types' => 'ALL',
                'split_by' => 'NO_SPLIT',
            ]);

            $summary = $analytics['all']['summary_metrics'] ?? null;

            if (is_array($summary)) {
                $metrics[$id] = self::set($summary);
            }
        }

        return $metrics;
    }

    /**
     * @param  array<string, mixed>  $values
     */
    private static function set(array $values): MetricSet
    {
        $outbound = self::int($values['OUTBOUND_CLICK'] ?? null);

        return MetricSet::of(
            impressions: self::int($values['IMPRESSION'] ?? null),
            clicks: $outbound,
            parts: [
                'saves' => self::int($values['SAVE'] ?? null),
                'pin_clicks' => self::int($values['PIN_CLICK'] ?? null),
                'outbound_clicks' => $outbound,
            ],
            engagement: self::int($values['ENGAGEMENT'] ?? null),
        );
    }
}
