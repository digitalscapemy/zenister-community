<?php

namespace App\Insights;

use App\Enums\PostTargetStatus;
use App\Models\Channel;
use App\Models\PostTarget;
use App\Models\Team;
use Carbon\CarbonImmutable;

/**
 * Best time to post: which weekday and hour the workspace's own posts did
 * best at. Read from the published posts and their newest engagement
 * number; never from a platform, and never from anybody else's data.
 *
 * How a cell is scored:
 *   - every post is compared with the average post of its own channel
 *     ("1.4" = 40% more engagement than that channel usually gets), so a
 *     big channel does not decide the answer for all channels;
 *   - a cell's score is the average of its posts' scores;
 *   - a cell with fewer than `min_cell_posts` posts is shown but never
 *     called a best time, and with fewer than `min_posts` measured posts
 *     in total nothing is ranked at all.
 *
 * Weekdays are 1 (Monday) to 7 (Sunday) and hours 0 to 23, both in the
 * workspace's timezone: the same convention as queue slots.
 */
class BestTimes
{
    public function __construct(private InsightsReport $report) {}

    /**
     * @param  list<string>|null  $channelIds  Null = all channels.
     * @param  string|null  $earliest  The first day (`Y-m-d`) the plan lets the workspace look at.
     * @return array{
     *     window: array{from: string, to: string, days: int},
     *     posts: int,
     *     measured: int,
     *     minimum: array{posts: int, cell_posts: int},
     *     enough: bool,
     *     reason: string|null,
     *     typical: float|null,
     *     cells: list<array{weekday: int, hour: int, posts: int, engagement: float, score: float, enough: bool}>,
     *     top: list<array{weekday: int, hour: int, posts: int, engagement: float, score: float}>,
     *     truncated: bool,
     * }
     */
    public function report(Team $team, string $timezone, ?array $channelIds = null, ?string $earliest = null, ?CarbonImmutable $now = null): array
    {
        $now ??= CarbonImmutable::now();
        $today = $now->setTimezone($timezone)->startOfDay();
        $from = $today->subDays(InsightsPolicy::bestTimeLookbackDays() - 1);

        if ($earliest !== null && $earliest > $from->format('Y-m-d')) {
            $from = CarbonImmutable::createFromFormat('!Y-m-d', $earliest, $timezone) ?: $from;
        }

        // Posts whose numbers have had time to settle.
        $until = $now->subHours(InsightsPolicy::bestTimeSettleHours());
        $last = $until->setTimezone($timezone)->startOfDay();
        $last = $last->lessThan($from) ? $from : $last;

        $alias = $this->report->alias(Channel::query()->where('team_id', $team->id)->get(['id', 'platform', 'external_id', 'disconnected_at']));

        if ($channelIds !== null) {
            $channelIds = [...$channelIds, ...array_keys(array_intersect($alias, $channelIds))];
        }

        $max = InsightsPolicy::bestTimeMaxPosts();

        $targets = PostTarget::query()
            ->where('team_id', $team->id)
            ->where('status', PostTargetStatus::Published->value)
            ->whereNull('removed_at')
            ->where('published_at', '>=', $from->utc())
            ->where('published_at', '<=', $until->utc())
            ->whereHas('post', fn ($query) => $query->where('livemode', true))
            ->when($channelIds !== null, fn ($query) => $query->whereIn('channel_id', $channelIds ?? []))
            ->orderByDesc('published_at')
            ->limit($max + 1)
            ->toBase()
            ->get(['channel_id', 'published_at', 'metrics_latest']);

        $truncated = $targets->count() > $max;
        $posts = [];

        foreach ($targets->take($max) as $target) {
            $latest = json_decode((string) $target->metrics_latest, true);
            $engagement = is_array($latest) && is_numeric($latest['engagement'] ?? null) ? (int) $latest['engagement'] : null;

            if ($engagement === null) {
                $posts[] = null;

                continue;
            }

            $at = CarbonImmutable::parse((string) $target->published_at, 'UTC')->setTimezone($timezone);

            $posts[] = [
                'channel' => $alias[$target->channel_id] ?? $target->channel_id,
                'weekday' => $at->dayOfWeekIso,
                'hour' => $at->hour,
                'engagement' => $engagement,
            ];
        }

        $measured = array_values(array_filter($posts));
        $minimum = ['posts' => InsightsPolicy::bestTimeMinPosts(), 'cell_posts' => InsightsPolicy::bestTimeMinCellPosts()];

        $result = [
            'window' => ['from' => $from->format('Y-m-d'), 'to' => $last->format('Y-m-d'), 'days' => (int) $from->diffInDays($last) + 1],
            'posts' => count($posts),
            'measured' => count($measured),
            'minimum' => $minimum,
            'enough' => false,
            'reason' => null,
            'typical' => null,
            'cells' => [],
            'top' => [],
            'truncated' => $truncated,
        ];

        if ($posts === []) {
            return [...$result, 'reason' => 'no_posts'];
        }

        if ($measured === []) {
            return [...$result, 'reason' => 'no_numbers'];
        }

        if (count($measured) < $minimum['posts']) {
            return [...$result, 'reason' => 'too_few'];
        }

        // What a post of each channel usually gets.
        $sums = $counts = [];

        foreach ($measured as $post) {
            $sums[$post['channel']] = ($sums[$post['channel']] ?? 0) + $post['engagement'];
            $counts[$post['channel']] = ($counts[$post['channel']] ?? 0) + 1;
        }

        $cells = [];
        $scored = 0;

        foreach ($measured as $post) {
            $average = $sums[$post['channel']] / $counts[$post['channel']];

            // A channel whose posts all got nothing has no "usual" to compare with.
            if ($average <= 0) {
                continue;
            }

            $key = $post['weekday'] * 100 + $post['hour'];
            $cells[$key] ??= ['weekday' => $post['weekday'], 'hour' => $post['hour'], 'posts' => 0, 'engagement' => 0, 'score' => 0.0];
            $cells[$key]['posts']++;
            $cells[$key]['engagement'] += $post['engagement'];
            $cells[$key]['score'] += $post['engagement'] / $average;
            $scored++;
        }

        if ($scored < $minimum['posts']) {
            return [...$result, 'reason' => 'no_engagement'];
        }

        ksort($cells);

        $cells = array_map(fn (array $cell): array => [
            'weekday' => $cell['weekday'],
            'hour' => $cell['hour'],
            'posts' => $cell['posts'],
            'engagement' => round($cell['engagement'] / $cell['posts'], 1),
            'score' => round($cell['score'] / $cell['posts'], 2),
            'enough' => $cell['posts'] >= $minimum['cell_posts'],
        ], array_values($cells));

        // Best first: cells with enough posts that beat the usual post.
        $top = array_values(array_filter($cells, fn (array $cell) => $cell['enough'] && $cell['score'] > 1.0));

        usort($top, fn (array $a, array $b) => [$b['score'], $b['posts'], $a['weekday'], $a['hour']] <=> [$a['score'], $a['posts'], $b['weekday'], $b['hour']]);

        return [
            ...$result,
            'enough' => true,
            'typical' => round(array_sum($sums) / array_sum($counts), 1),
            'cells' => $cells,
            'top' => array_map(
                fn (array $cell): array => ['weekday' => $cell['weekday'], 'hour' => $cell['hour'], 'posts' => $cell['posts'], 'engagement' => $cell['engagement'], 'score' => $cell['score']],
                array_slice($top, 0, InsightsPolicy::bestTimeTop()),
            ),
        ];
    }
}
