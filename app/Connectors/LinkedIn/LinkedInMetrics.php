<?php

namespace App\Connectors\LinkedIn;

use App\Connectors\Manifest\MetricsProfile;
use App\Connectors\Metrics\MetricsReader;
use App\Connectors\Runtime\ChannelContext;
use App\Connectors\Runtime\ChannelMetrics;
use App\Connectors\Runtime\MetricSet;
use App\Models\Channel;
use Carbon\CarbonImmutable;

/**
 * LinkedIn insights for Company Pages (Community Management API,
 * `r_organization_social` and `rw_organization_admin`).
 *
 * Channel: followers from `networkSizes`, the Page's share statistics per
 * day. Posts: the same statistics per share or UGC post. LinkedIn gives a
 * personal profile no statistics through this API, so profiles have none.
 */
final class LinkedInMetrics extends MetricsReader
{
    private const API = 'https://api.linkedin.com/rest';

    private const ORGANIZATION = 'urn:li:organization:';

    protected function label(): string
    {
        return 'LinkedIn';
    }

    public function metrics(): MetricsProfile
    {
        return new MetricsProfile(
            channel: ['impressions', 'reach', 'engagement', 'clicks', 'followers'],
            post: ['impressions', 'reach', 'engagement', 'clicks'],
            // LinkedIn keeps a rolling 12 months.
            historyDays: 360,
            maxRangeDays: 90,
            correctionDays: 2,
            postBatch: 20,
            postLimit: 200,
            notes: [
                'reach' => 'Unique impressions.',
            ],
        );
    }

    public function supportsChannel(Channel $channel): bool
    {
        return str_starts_with((string) $channel->external_id, self::ORGANIZATION);
    }

    public function channelMetrics(ChannelContext $ctx, CarbonImmutable $from, CarbonImmutable $to): ChannelMetrics
    {
        $urn = (string) $ctx->channel->external_id;

        $size = $this->get(
            $ctx,
            self::API.'/networkSizes/'.rawurlencode($urn).'?edgeType=COMPANY_FOLLOWED_BY_MEMBER',
            headers: $this->headers($ctx),
        );

        // Rest.li 2.0: the structure characters stay as they are, only the values are encoded.
        $interval = sprintf('(timeRange:(start:%d,end:%d),timeGranularityType:DAY)', $from->getTimestampMs(), $to->addDay()->getTimestampMs());

        $statistics = $this->get(
            $ctx,
            self::API.'/organizationalEntityShareStatistics?q=organizationalEntity&organizationalEntity='.rawurlencode($urn).'&timeIntervals='.$interval,
            headers: $this->headers($ctx),
        );

        $wanted = array_flip(self::dayKeys($from, $to));
        $days = [];

        foreach ((array) ($statistics['elements'] ?? []) as $element) {
            $start = $element['timeRange']['start'] ?? null;

            if (! is_numeric($start)) {
                continue;
            }

            $day = CarbonImmutable::createFromTimestampMsUTC((int) $start)->setTimezone($from->getTimezone())->format('Y-m-d');

            if (isset($wanted[$day])) {
                $days[$day] = self::set((array) ($element['totalShareStatistics'] ?? []));
            }
        }

        return new ChannelMetrics(self::int($size['firstDegreeSize'] ?? null), $days);
    }

    public function postMetrics(ChannelContext $ctx, array $externalIds): array
    {
        $lists = ['shares' => [], 'ugcPosts' => []];

        foreach ($externalIds as $urn) {
            if (str_starts_with($urn, 'urn:li:share:')) {
                $lists['shares'][] = rawurlencode($urn);
            } elseif (str_starts_with($urn, 'urn:li:ugcPost:')) {
                $lists['ugcPosts'][] = rawurlencode($urn);
            }
        }

        $metrics = [];

        foreach ($lists as $parameter => $urns) {
            if ($urns === []) {
                continue;
            }

            $statistics = $this->get(
                $ctx,
                self::API.'/organizationalEntityShareStatistics?q=organizationalEntity&organizationalEntity='.rawurlencode((string) $ctx->channel->external_id)
                    ."&{$parameter}=List(".implode(',', $urns).')',
                headers: $this->headers($ctx),
            );

            foreach ((array) ($statistics['elements'] ?? []) as $element) {
                $urn = $element['share'] ?? $element['ugcPost'] ?? null;

                if (is_string($urn)) {
                    $metrics[$urn] = self::set((array) ($element['totalShareStatistics'] ?? []));
                }
            }
        }

        return $metrics;
    }

    /**
     * @param  array<string, mixed>  $statistics
     */
    private static function set(array $statistics): MetricSet
    {
        return MetricSet::of(
            impressions: self::int($statistics['impressionCount'] ?? null),
            reach: self::int($statistics['uniqueImpressionsCount'] ?? null),
            clicks: self::int($statistics['clickCount'] ?? null),
            parts: [
                'likes' => self::int($statistics['likeCount'] ?? null),
                'comments' => self::int($statistics['commentCount'] ?? null),
                'shares' => self::int($statistics['shareCount'] ?? null),
            ],
        );
    }

    /**
     * @return array<string, string>
     */
    private function headers(ChannelContext $ctx): array
    {
        return [
            'LinkedIn-Version' => preg_match('/^\d{6}$/', (string) $ctx->app->apiVersion) === 1 ? (string) $ctx->app->apiVersion : LinkedInConnector::DEFAULT_VERSION,
            'X-Restli-Protocol-Version' => '2.0.0',
        ];
    }
}
