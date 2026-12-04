<?php

namespace App\Http\Controllers\Api\V1;

use App\Api\ApiContext;
use App\Api\ApiTime;
use App\Api\Input;
use App\Api\Pagination\CursorPaginator;
use App\Api\Problems\Problem;
use App\Api\PublicId;
use App\Enums\TeamPermission;
use App\Insights\BestTimes;
use App\Insights\DateRange;
use App\Insights\InsightsCsv;
use App\Insights\InsightsHistory;
use App\Insights\InsightsPolicy;
use App\Insights\InsightsReport;
use App\Posts\ScheduleTime;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Insights (docs/API.md section 4.11): the numbers of App\Insights, the
 * same report the Insights screen reads. The plan gate (`402
 * feature_not_in_plan`) and the `heavy` bucket are on the routes.
 *
 * A period is whole days in the workspace's timezone: `range` (a preset),
 * or `from` and `to` as `YYYY-MM-DD`, both included. Default: the last 30
 * days. A metric a platform does not report is `null`, never `0`. Posts
 * made with a test key are never counted.
 */
class InsightsController extends ApiController
{
    private const PRESETS = ['7d', '30d', '90d', 'this_month', 'last_month'];

    private const POST_SORTS = ['-published_at' => 'published_at', '-impressions' => 'impressions', '-reach' => 'reach', '-engagement' => 'engagement', '-clicks' => 'clicks'];

    public function __construct(
        private InsightsReport $report,
        private InsightsHistory $history,
    ) {}

    /**
     * E45 · `GET /insights/overview`: totals, the period before, and one
     * row per day; for all channels or one (`channel_id`).
     */
    public function overview(Request $request): JsonResponse
    {
        $query = Input::query($request, [...self::periodRules(), 'channel_id' => ['sometimes', 'string']]);

        $context = $this->context($request);
        $range = $this->range($context, $query);
        $only = $this->channelFilter($context, $query['channel_id'] ?? null);

        return response()->json([
            ...self::period($range),
            ...self::summary($this->report->summary($context->team, $range, $only)),
        ]);
    }

    /**
     * `GET /insights/channels`: one row per channel with its totals, the
     * period before and how its followers moved.
     */
    public function channels(Request $request): JsonResponse
    {
        $query = Input::query($request, self::periodRules());

        $context = $this->context($request);
        $range = $this->range($context, $query);

        $rows = array_column($this->report->channelRows($context->team, $range), null, 'channel_id');
        $data = [];

        foreach ($this->report->channels($context->team) as $channel) {
            $row = $rows[$channel['id']] ?? null;

            $data[] = [
                'channel_id' => PublicId::encode(PublicId::CHANNEL, $channel['id']),
                'platform' => $channel['platform'],
                'name' => $channel['name'],
                'handle' => $channel['handle'],
                'connected' => $channel['connected'],
                'status' => $channel['status'],
                'message' => $channel['message'],
                'synced_at' => ApiTime::fromIso($channel['synced_at']),
                // The metrics this platform reports at all.
                'reported' => $channel['reported'],
                'totals' => $row['totals'] ?? null,
                'previous' => $row['previous'] ?? null,
                'follower_change' => $row['follower_change'] ?? null,
                'posts_published' => $row['posts'] ?? 0,
                'engagement_rate' => $row['engagement_rate'] ?? null,
            ];
        }

        return response()->json([...self::period($range), 'data' => $data]);
    }

    /**
     * E46 · `GET /insights/channels/{channel_id}`: the overview of one channel.
     */
    public function channel(Request $request): JsonResponse
    {
        $query = Input::query($request, self::periodRules());

        $context = $this->context($request);
        $range = $this->range($context, $query);

        $public = $request->route('channel');
        $id = $this->id($request, 'channel', PublicId::CHANNEL, 'channel');
        $channel = collect($this->report->channels($context->team))->firstWhere('id', $id) ?? throw Problem::notFound('channel', $public);

        return response()->json([
            'channel_id' => $public,
            'platform' => $channel['platform'],
            ...self::period($range),
            ...self::summary($this->report->summary($context->team, $range, [$id])),
        ]);
    }

    /**
     * E47 · `GET /insights/posts`: what was published in the period, with
     * its newest numbers. Sort: `-published_at` (default), `-impressions`,
     * `-reach`, `-engagement`, `-clicks`.
     */
    public function posts(Request $request): JsonResponse
    {
        $query = Input::query($request, [
            ...self::periodRules(),
            'channel_id' => ['sometimes', 'string'],
            'q' => ['sometimes', 'string', 'max:100'],
            'sort' => ['sometimes', 'string', 'in:'.implode(',', array_keys(self::POST_SORTS))],
            'limit' => Input::limitRule(),
            'cursor' => Input::cursorRule(),
        ]);

        $context = $this->context($request);
        $range = $this->range($context, $query);
        $only = $this->channelFilter($context, $query['channel_id'] ?? null);
        $sort = $query['sort'] ?? '-published_at';
        $search = trim((string) ($query['q'] ?? ''));

        $result = $this->report->posts($context->team, $range, $only, self::POST_SORTS[$sort], $search === '' ? null : $search, InsightsPolicy::maxReportPosts());

        [$page, $next] = CursorPaginator::slice(
            $result['data'],
            (int) ($query['limit'] ?? 25),
            $query['cursor'] ?? null,
            "insights_posts|{$context->team->id}|".json_encode([$range->fromKey(), $range->toKey(), $only, $sort, $search]),
        );

        return $this->page(array_map(fn (array $post) => [
            'post_target_id' => PublicId::encode(PublicId::POST_TARGET, $post['id']),
            'post_id' => PublicId::encode(PublicId::POST, $post['post_id']),
            'channel_id' => PublicId::encode(PublicId::CHANNEL, $post['channel_id']),
            'platform' => $post['platform'],
            'text_preview' => $post['text'],
            'permalink' => $post['permalink'],
            'published_at' => ApiTime::fromIso($post['published_at']),
            'synced_at' => ApiTime::fromIso($post['synced_at']),
            'metrics' => $post['metrics'],
        ], $page), $next);
    }

    /**
     * E48 · `GET /insights/best_times`: the hours of the week at which the
     * workspace's own posts did best. `enough: false` means too few posts
     * to say; `reason` says why.
     */
    public function bestTimes(Request $request, BestTimes $bestTimes): JsonResponse
    {
        $query = Input::query($request, ['channel_id' => ['sometimes', 'string']]);

        $context = $this->context($request);
        $timezone = ScheduleTime::zone($context->team);
        $only = $this->channelFilter($context, $query['channel_id'] ?? null);

        $report = $bestTimes->report($context->team, $timezone, $only, $this->history->earliest($context->team, $timezone));

        return response()->json([
            'timezone' => $timezone,
            'from' => $report['window']['from'],
            'to' => $report['window']['to'],
            'metric' => 'engagement',
            'sample_size' => $report['measured'],
            'enough' => $report['enough'],
            'reason' => $report['reason'],
            // 1 = Monday … 7 = Sunday, and the hour of the day, both in the workspace's timezone.
            'data' => array_map(fn (array $cell) => [
                'weekday' => $cell['weekday'],
                'hour' => $cell['hour'],
                'score' => $cell['score'],
                'posts' => $cell['posts'],
            ], $report['top']),
        ]);
    }

    /**
     * E49 · `GET /insights/export`: `report` = `overview` (one row per
     * day), `channels` or `posts`, as CSV. Errors are still problem+json.
     */
    public function export(Request $request): StreamedResponse
    {
        $query = Input::query($request, [
            ...self::periodRules(),
            'report' => ['required', 'string', 'in:overview,channels,posts'],
            'channel_id' => ['sometimes', 'string'],
        ]);

        $context = $this->context($request);

        if (! $context->allows(TeamPermission::ExportInsights)) {
            throw Problem::roleForbidden(TeamPermission::ExportInsights);
        }

        $range = $this->range($context, $query);
        $only = $this->channelFilter($context, $query['channel_id'] ?? null);
        $channels = $this->report->channels($context->team);

        $rows = match ($query['report']) {
            'channels' => InsightsCsv::channels($channels, $this->report->channelRows($context->team, $range)),
            'posts' => InsightsCsv::posts(
                $this->report->posts($context->team, $range, $only, 'published_at', null, InsightsPolicy::maxReportPosts())['data'],
                array_column($channels, 'name', 'id'),
            ),
            default => InsightsCsv::daily($this->report->summary($context->team, $range, $only)['daily']),
        };

        return response()->streamDownload(function () use ($rows): void {
            $stream = fopen('php://output', 'w');

            if ($stream !== false) {
                InsightsCsv::write($stream, $rows);
                fclose($stream);
            }
        }, "zenister-insights-{$query['report']}-{$range->fromKey()}-to-{$range->toKey()}.csv", [
            'Content-Type' => 'text/csv; charset=UTF-8',
            'Cache-Control' => 'no-store',
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private static function periodRules(): array
    {
        return [
            'range' => ['sometimes', 'string', 'in:'.implode(',', self::PRESETS)],
            'from' => ['required_with:to', 'string', 'date_format:Y-m-d'],
            'to' => ['required_with:from', 'string', 'date_format:Y-m-d'],
        ];
    }

    /**
     * The period a request asks for. Refused, never bent: a period that is
     * backwards or too long, and one that starts before the history the
     * plan includes (`402`).
     *
     * @param  array<string, mixed>  $query
     */
    private function range(ApiContext $context, array $query): DateRange
    {
        if (isset($query['range'], $query['from'])) {
            throw Problem::invalid('range', 'mutually_exclusive', 'Send `range`, or `from` and `to`.');
        }

        if (isset($query['from'], $query['to'])) {
            if ($query['from'] > $query['to']) {
                throw Problem::invalid('to', 'invalid_value', '`to` is before `from`.');
            }

            $days = (int) CarbonImmutable::parse($query['from'])->diffInDays(CarbonImmutable::parse($query['to'])) + 1;

            if ($days > InsightsPolicy::maxRangeDays()) {
                throw Problem::invalid('from', 'invalid_value', 'A period can be at most '.InsightsPolicy::maxRangeDays().' days.');
            }
        }

        $range = DateRange::resolve($query['range'] ?? null, $query['from'] ?? null, $query['to'] ?? null, ScheduleTime::zone($context->team));

        $this->history->ensure($context->team, $range);

        return $range;
    }

    /**
     * @return array<string, mixed>
     */
    private static function period(DateRange $range): array
    {
        return [
            'from' => $range->fromKey(),
            'to' => $range->toKey(),
            'days' => $range->days(),
            'timezone' => $range->timezone(),
        ];
    }

    /**
     * @param  array<string, mixed>  $summary  `InsightsReport::summary()`.
     * @return array<string, mixed>
     */
    private static function summary(array $summary): array
    {
        return [
            'synced_at' => ApiTime::fromIso($summary['synced_at']),
            'totals' => $summary['totals'],
            'previous' => $summary['previous'],
            'follower_change' => $summary['follower_change'],
            'posts_published' => $summary['posts_published'],
            'previous_posts_published' => $summary['previous_posts_published'],
            'daily' => $summary['daily'],
        ];
    }

    /**
     * `channel_id` as the report takes it. A channel Insights does not
     * know is refused: an empty report would look like a quiet month.
     *
     * @return list<string>|null
     */
    private function channelFilter(ApiContext $context, mixed $publicId): ?array
    {
        if ($publicId === null) {
            return null;
        }

        $id = PublicId::uuid(PublicId::CHANNEL, $publicId);

        if ($id === null || ! in_array($id, array_column($this->report->channels($context->team), 'id'), true)) {
            throw Problem::notFound('channel', $publicId);
        }

        return [$id];
    }
}
