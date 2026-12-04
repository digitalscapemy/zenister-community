<?php

namespace App\Connectors\Runtime;

/**
 * What `MetricsSource::channelMetrics()` answers: the follower count as it
 * is right now (platforms rarely give its history) and the numbers per day.
 */
final readonly class ChannelMetrics
{
    /**
     * @param  int|null  $followers  Followers right now; null when the platform does not report them.
     * @param  array<string, MetricSet>  $days  Day (`Y-m-d`) => what happened that day.
     */
    public function __construct(
        public ?int $followers = null,
        public array $days = [],
    ) {}
}
