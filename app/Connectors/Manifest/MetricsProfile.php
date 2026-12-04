<?php

namespace App\Connectors\Manifest;

/**
 * The insights part of a connector's manifest: which of the uniform metrics
 * a platform reports, and the limits the sync has to respect. Static data,
 * no IO. See docs/ARCHITECTURE.md section 4.2 (`metrics`).
 */
final readonly class MetricsProfile
{
    public const IMPRESSIONS = 'impressions';

    public const REACH = 'reach';

    public const ENGAGEMENT = 'engagement';

    public const CLICKS = 'clicks';

    public const FOLLOWERS = 'followers';

    public const VIDEO_VIEWS = 'video_views';

    /** The five metrics every screen shows, in order. */
    public const UNIFORM = [self::IMPRESSIONS, self::REACH, self::ENGAGEMENT, self::CLICKS, self::FOLLOWERS];

    /** The ones that add up over days (followers is a level). */
    public const FLOWS = [self::IMPRESSIONS, self::REACH, self::ENGAGEMENT, self::CLICKS];

    /**
     * @param  list<string>  $channel  Metrics the platform reports per day for the whole channel.
     * @param  list<string>  $post  Metrics it reports for one post.
     * @param  int  $historyDays  How far back channel days can be read. 0 = the platform keeps no daily history: numbers start with the first sync.
     * @param  int  $maxRangeDays  Most days in one `channelMetrics()` call.
     * @param  int  $correctionDays  The platform may still change this many past days; they are read again and not final yet.
     * @param  int  $postBatch  Most post IDs in one `postMetrics()` call.
     * @param  int  $postLimit  Most posts refreshed in one sync (newest first).
     * @param  int  $postWindowDays  Posts older than this are no longer refreshed.
     * @param  array<string, string>  $notes  Metric => what it means on this platform, or why it is missing. Shown as a hint.
     */
    public function __construct(
        public array $channel = [],
        public array $post = [],
        public int $historyDays = 0,
        public int $maxRangeDays = 30,
        public int $correctionDays = 2,
        public int $postBatch = 1,
        public int $postLimit = 100,
        public int $postWindowDays = 90,
        public array $notes = [],
    ) {}

    /**
     * Whether a channel of this platform ever shows a number for the
     * metric: reported for the channel itself, or added up from its posts.
     */
    public function reports(string $metric): bool
    {
        return in_array($metric, $this->channel, true) || in_array($metric, $this->post, true);
    }

    /**
     * Metrics the platform only reports per post: the sync adds up what
     * the posts gained in a day to get the channel's number.
     *
     * @return list<string>
     */
    public function derived(): array
    {
        return array_values(array_diff(array_intersect(self::FLOWS, $this->post), $this->channel));
    }

    /**
     * @return array{reported: list<string>, post: list<string>, history_days: int, notes: array<string, string>}
     */
    public function toArray(): array
    {
        return [
            'reported' => array_values(array_filter(self::UNIFORM, fn (string $metric) => $this->reports($metric))),
            'post' => $this->post,
            'history_days' => $this->historyDays,
            'notes' => $this->notes,
        ];
    }
}
