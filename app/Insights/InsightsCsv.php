<?php

namespace App\Insights;

/**
 * The CSV forms of the Insights reports. A metric nobody reported is an
 * empty cell, not 0.
 */
final class InsightsCsv
{
    private const WEEKDAYS = [1 => 'Monday', 2 => 'Tuesday', 3 => 'Wednesday', 4 => 'Thursday', 5 => 'Friday', 6 => 'Saturday', 7 => 'Sunday'];

    /**
     * One row per day.
     *
     * @param  list<array<string, mixed>>  $daily  `InsightsReport::summary()['daily']`.
     * @return list<list<string|int|float|null>>
     */
    public static function daily(array $daily): array
    {
        $rows = [['date', 'impressions', 'reach', 'engagement', 'clicks', 'followers', 'posts_published']];

        foreach ($daily as $day) {
            $rows[] = [$day['date'], $day['impressions'], $day['reach'], $day['engagement'], $day['clicks'], $day['followers'], $day['posts']];
        }

        return $rows;
    }

    /**
     * One row per channel.
     *
     * @param  list<array<string, mixed>>  $channels  `InsightsReport::channels()`.
     * @param  list<array<string, mixed>>  $rows  `InsightsReport::channelRows()`.
     * @return list<list<string|int|float|null>>
     */
    public static function channels(array $channels, array $rows): array
    {
        $byId = array_column($rows, null, 'channel_id');
        $lines = [['channel', 'handle', 'platform', 'followers', 'follower_change', 'posts_published', 'impressions', 'reach', 'engagement', 'engagement_rate', 'clicks']];

        foreach ($channels as $channel) {
            $row = $byId[$channel['id']] ?? null;
            $totals = $row['totals'] ?? [];

            $lines[] = [
                $channel['name'], $channel['handle'], $channel['platform'],
                $totals['followers'] ?? null, $row['follower_change'] ?? null, $row['posts'] ?? 0,
                $totals['impressions'] ?? null, $totals['reach'] ?? null, $totals['engagement'] ?? null,
                $row['engagement_rate'] ?? null, $totals['clicks'] ?? null,
            ];
        }

        return $lines;
    }

    /**
     * One row per published post.
     *
     * @param  list<array<string, mixed>>  $posts  `InsightsReport::posts()['data']`.
     * @param  array<string, string>  $channelNames  Channel ID => name.
     * @return list<list<string|int|float|null>>
     */
    public static function posts(array $posts, array $channelNames): array
    {
        $lines = [['published_at', 'channel', 'platform', 'text', 'link', 'impressions', 'reach', 'engagement', 'clicks', 'video_views', 'likes', 'comments', 'shares', 'saves']];

        foreach ($posts as $post) {
            $lines[] = [
                $post['published_at'], $channelNames[$post['channel_id']] ?? '', $post['platform'], $post['text'], $post['permalink'],
                $post['metrics']['impressions'], $post['metrics']['reach'], $post['metrics']['engagement'], $post['metrics']['clicks'], $post['metrics']['video_views'],
                $post['breakdown']['likes'] ?? null, $post['breakdown']['comments'] ?? null, $post['breakdown']['shares'] ?? null, $post['breakdown']['saves'] ?? null,
            ];
        }

        return $lines;
    }

    /**
     * Followers per day, one column per channel.
     *
     * @param  list<array<string, mixed>>  $channels  `InsightsReport::channels()`.
     * @param  list<array{channel_id: string, points: list<array{date: string, followers: int|null}>}>  $series  `InsightsReport::followerSeries()`.
     * @param  list<string>  $days  Every day of the range.
     * @return list<list<string|int|float|null>>
     */
    public static function followers(array $channels, array $series, array $days): array
    {
        $names = array_column($channels, 'name', 'id');
        $columns = [];

        foreach ($series as $one) {
            $columns[] = array_column($one['points'], 'followers', 'date');
        }

        $lines = [['date', ...array_map(fn (array $one) => $names[$one['channel_id']] ?? $one['channel_id'], $series)]];

        foreach ($days as $day) {
            $lines[] = [$day, ...array_map(fn (array $column) => $column[$day] ?? null, $columns)];
        }

        return $lines;
    }

    /**
     * The best-time table: one row per weekday and hour that had posts.
     * With too few posts there are no rows, only the header and why.
     *
     * @param  array<string, mixed>  $report  `BestTimes::report()`.
     * @return list<list<string|int|float|null>>
     */
    public static function bestTimes(array $report): array
    {
        $lines = [['weekday', 'hour', 'posts', 'average_engagement', 'compared_with_usual', 'enough_posts', 'best_time_rank']];
        $rank = [];

        foreach ($report['top'] as $position => $cell) {
            $rank[$cell['weekday'] * 100 + $cell['hour']] = $position + 1;
        }

        foreach ($report['cells'] as $cell) {
            $lines[] = [
                self::WEEKDAYS[$cell['weekday']] ?? (string) $cell['weekday'],
                sprintf('%02d:00', $cell['hour']),
                $cell['posts'],
                $cell['engagement'],
                $cell['score'],
                $cell['enough'] ? 'yes' : 'no',
                $rank[$cell['weekday'] * 100 + $cell['hour']] ?? null,
            ];
        }

        if (! $report['enough']) {
            $lines[] = ["Not enough posts yet: {$report['measured']} with an engagement number, {$report['minimum']['posts']} needed."];
        }

        return $lines;
    }

    /**
     * One post day by day: the totals since it went out, as they stood.
     *
     * @param  array<string, mixed>  $post  `InsightsReport::post()`.
     * @return list<list<string|int|float|null>>
     */
    public static function postDaily(array $post): array
    {
        $lines = [['date', 'impressions', 'reach', 'engagement', 'clicks', 'video_views']];

        foreach ($post['daily'] as $day) {
            $lines[] = [$day['date'], $day['impressions'], $day['reach'], $day['engagement'], $day['clicks'], $day['video_views']];
        }

        return $lines;
    }

    /**
     * Write rows to a stream as CSV.
     *
     * @param  resource  $stream
     * @param  list<list<string|int|float|null>>  $rows
     */
    public static function write($stream, array $rows): void
    {
        foreach ($rows as $row) {
            fputcsv($stream, array_map(self::cell(...), $row), ',', '"', '');
        }
    }

    /**
     * Text that a spreadsheet would run as a formula is made plain text.
     */
    private static function cell(string|int|float|null $value): string
    {
        if ($value === null) {
            return '';
        }

        if (! is_string($value)) {
            return (string) $value;
        }

        return preg_match('/^[=+\-@\t\r]/', $value) === 1 ? "'".$value : $value;
    }
}
