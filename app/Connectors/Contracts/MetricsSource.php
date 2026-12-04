<?php

namespace App\Connectors\Contracts;

use App\Connectors\Manifest\MetricsProfile;
use App\Connectors\Runtime\ChannelContext;
use App\Connectors\Runtime\ChannelMetrics;
use App\Connectors\Runtime\ConnectorException;
use App\Connectors\Runtime\MetricSet;
use App\Models\Channel;
use Carbon\CarbonImmutable;

/**
 * Reading a platform's numbers: what a channel did per day and what each
 * published post has gathered. See docs/ARCHITECTURE.md sections 4.1 and 7.2.
 *
 * Like every connector part it is stateless and does no database work. The
 * sync (App\Actions\Insights\SyncChannelInsights) refreshes tokens, stores
 * the numbers, waits when the platform asks and decides what a failure
 * means; a source only talks to the platform.
 *
 * The one rule every source keeps: a number the platform does not report is
 * null, never 0.
 */
interface MetricsSource
{
    /**
     * Which metrics the platform reports and how far back. Static, no IO.
     */
    public function metrics(): MetricsProfile;

    /**
     * Whether this kind of account has numbers at all (LinkedIn reports for
     * Company Pages, not for personal profiles). No IO.
     */
    public function supportsChannel(Channel $channel): bool;

    /**
     * The channel's numbers for every day from `$from` to `$to`, both
     * included. Both are the start of a day in the workspace's timezone.
     * Days the platform has nothing for are left out. Never asked for more
     * than `metrics()->maxRangeDays` days at once.
     *
     * @throws ConnectorException
     */
    public function channelMetrics(ChannelContext $ctx, CarbonImmutable $from, CarbonImmutable $to): ChannelMetrics;

    /**
     * The totals of published posts since they went out, by the ID
     * `StepResult::published()` returned. Posts the platform no longer
     * knows are left out. Never asked for more than `metrics()->postBatch`
     * IDs at once.
     *
     * @param  list<string>  $externalIds
     * @return array<string, MetricSet>
     *
     * @throws ConnectorException
     */
    public function postMetrics(ChannelContext $ctx, array $externalIds): array;
}
