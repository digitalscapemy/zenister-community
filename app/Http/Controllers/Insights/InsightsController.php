<?php

namespace App\Http\Controllers\Insights;

use App\Actions\Insights\ApplyBestTimeSlots;
use App\Actions\Insights\RequestInsightsSync;
use App\Entitlements\Entitlements;
use App\Entitlements\Feature;
use App\Enums\TeamPermission;
use App\Http\Controllers\Controller;
use App\Insights\BestTimes;
use App\Insights\DateRange;
use App\Insights\HistoryLimitExceeded;
use App\Insights\InsightsCsv;
use App\Insights\InsightsHistory;
use App\Insights\InsightsPolicy;
use App\Insights\InsightsReport;
use App\Models\Channel;
use App\Models\Team;
use App\Posts\ScheduleTime;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

class InsightsController extends Controller
{
    public const VIEWS = ['overview', 'channels', 'posts', 'best_time'];

    /** What `export.csv?report=` answers: the views, and the two tables inside them. */
    public const REPORTS = [...self::VIEWS, 'followers', 'post'];

    /** Posts shown in the Posts view. The export has them all. */
    private const POSTS_SHOWN = 50;

    /**
     * The Insights screen: the three views read the same props.
     */
    public function show(Request $request, InsightsReport $report, Entitlements $entitlements, InsightsHistory $history, BestTimes $bestTimes): Response
    {
        Gate::authorize('workspace', TeamPermission::ViewInsights);

        $team = $this->team($request);
        $range = $this->range($request, $team);
        $view = in_array($request->query('view'), self::VIEWS, true) ? $request->query('view') : 'overview';

        $props = [
            'view' => $view,
            'range' => $range->toArray(),
            'max_range_days' => InsightsPolicy::maxRangeDays(),
            'refresh_cooldown' => InsightsPolicy::refreshCooldown(),
        ];

        // Not in the plan: the screen says so and reads nothing.
        if (! $entitlements->for($team)->allows(Feature::Insights)) {
            return Inertia::render('insights', [...$props, 'locked' => true]);
        }

        $channels = $report->channels($team);
        $channelId = $this->channelFilter($request, $channels);
        $only = $channelId === null ? null : [$channelId];
        $sort = in_array($request->query('sort'), InsightsReport::SORTS, true) ? (string) $request->query('sort') : 'published_at';
        $search = is_string($request->query('q')) ? mb_substr(trim($request->query('q')), 0, 100) : '';
        $limit = $history->toArray($team, $range->timezone());

        $props = [
            ...$props,
            'locked' => false,
            'history' => $limit,
            'refused' => null,
            'filters' => ['channel' => $channelId, 'sort' => $sort, 'q' => $search],
            'channels' => $channels,
            // Drives the "connect a channel" empty state.
            'connected_channels' => Channel::query()->where('team_id', $team->id)->connected()->count(),
        ];

        // Days the plan does not reach back to: the screen says so and reads nothing.
        if ($limit['earliest'] !== null && $range->fromKey() < $limit['earliest']) {
            return Inertia::render('insights', [
                ...$props,
                'refused' => ['message' => HistoryLimitExceeded::sentence((int) $limit['days'], $limit['earliest'])],
            ]);
        }

        $top = $report->posts($team, $range, $only, 'engagement', null, 25)['data'];

        return Inertia::render('insights', [
            ...$props,
            'summary' => $report->summary($team, $range, $only),
            'channel_rows' => $report->channelRows($team, $range),
            'posts' => $report->posts($team, $range, $only, $sort, $search === '' ? null : $search, self::POSTS_SHOWN),
            // Posts without any number yet are not "top" at anything.
            'top_posts' => array_slice(array_values(array_filter($top, fn (array $post) => $post['metrics']['engagement'] !== null || $post['metrics']['impressions'] !== null)), 0, 5),
            // Only what the open view draws.
            'follower_series' => $view === 'channels' && $channelId === null ? $report->followerSeries($team, $range) : [],
            'best_time' => $view === 'best_time' ? $bestTimes->report($team, $range->timezone(), $only, $limit['earliest']) : null,
        ]);
    }

    /**
     * One published post for the detail drawer: its numbers day by day (JSON).
     */
    public function post(Request $request, InsightsReport $report, Entitlements $entitlements, InsightsHistory $history): JsonResponse
    {
        Gate::authorize('workspace', TeamPermission::ViewInsights);

        $team = $this->team($request);
        $entitlements->for($team)->ensureFeature(Feature::Insights);

        return response()->json(['post' => $this->postDetail($team, $report, $history, $request->route('target'))]);
    }

    /**
     * Turn best times into queue slots of one channel (JSON). Only times
     * the report itself names are accepted: nothing here can be made up.
     */
    public function slots(Request $request, InsightsReport $report, BestTimes $bestTimes, Entitlements $entitlements, InsightsHistory $history, ApplyBestTimeSlots $action): JsonResponse
    {
        Gate::authorize('workspace', TeamPermission::ViewInsights);

        $team = $this->team($request);
        $entitlements->for($team)->ensureFeature(Feature::Insights);

        $input = $request->validate([
            'channel' => ['required', 'uuid'],
            // The channel filter the heatmap was read with; null = all channels.
            'source' => ['nullable', 'uuid'],
            'cells' => ['required', 'array', 'min:1', 'max:'.InsightsPolicy::bestTimeTop()],
            'cells.*.weekday' => ['required', 'integer', 'min:1', 'max:7'],
            'cells.*.hour' => ['required', 'integer', 'min:0', 'max:23'],
            'replace' => ['sometimes', 'boolean'],
        ]);

        $channel = Channel::query()->where('team_id', $team->id)->connected()->whereKey((string) $input['channel'])->firstOrFail();
        $source = $input['source'] ?? null;

        if ($source !== null && ! in_array($source, array_column($report->channels($team), 'id'), true)) {
            throw ValidationException::withMessages(['source' => 'That channel is not part of this workspace.']);
        }

        $timezone = ScheduleTime::zone($team);
        $best = $bestTimes->report($team, $timezone, $source === null ? null : [$source], $history->earliest($team, $timezone));
        $named = [];

        foreach ($best['top'] as $cell) {
            $named[$cell['weekday'] * 100 + $cell['hour']] = true;
        }

        $cells = [];

        foreach ($input['cells'] as $cell) {
            $key = (int) $cell['weekday'] * 100 + (int) $cell['hour'];

            if (! isset($named[$key])) {
                throw ValidationException::withMessages(['cells' => 'These are no longer the best times. Reload the page and try again.']);
            }

            $cells[$key] = ['weekday' => (int) $cell['weekday'], 'hour' => (int) $cell['hour']];
        }

        return response()->json([
            'channel_id' => $channel->id,
            ...$action->handle($request->user(), $channel, array_values($cells), (bool) ($input['replace'] ?? false)),
        ]);
    }

    /**
     * The current view as CSV, with the current range and channel filter.
     */
    public function csv(Request $request, InsightsReport $report, Entitlements $entitlements, InsightsHistory $history, BestTimes $bestTimes): StreamedResponse
    {
        Gate::authorize('workspace', TeamPermission::ExportInsights);

        $team = $this->team($request);
        $entitlements->for($team)->ensureFeature(Feature::Insights);

        $range = $this->range($request, $team);
        $channels = $report->channels($team);
        $channelId = $this->channelFilter($request, $channels);
        $only = $channelId === null ? null : [$channelId];
        $kind = in_array($request->query('report'), self::REPORTS, true) ? (string) $request->query('report') : 'overview';
        $name = "{$kind}-{$range->fromKey()}-to-{$range->toKey()}";

        if ($kind === 'best_time') {
            // Its own window (the last weeks the plan reaches), not the range.
            $best = $bestTimes->report($team, $range->timezone(), $only, $history->earliest($team, $range->timezone()));
            $name = "best-time-{$best['window']['from']}-to-{$best['window']['to']}";
            $rows = InsightsCsv::bestTimes($best);
        } elseif ($kind === 'post') {
            $post = $this->postDetail($team, $report, $history, $request->query('post'));
            $name = 'post-'.substr((string) $post['id'], 0, 8);
            $rows = InsightsCsv::postDaily($post);
        } else {
            // 402 with the upgrade sentence when the range starts before the plan's history.
            $history->ensure($team, $range);
        }

        $rows ??= match ($kind) {
            'followers' => InsightsCsv::followers($channels, $report->followerSeries($team, $range), $range->keys()),
            'channels' => InsightsCsv::channels($channels, $report->channelRows($team, $range)),
            'posts' => InsightsCsv::posts(
                $report->posts($team, $range, $only, 'published_at', null, InsightsPolicy::maxReportPosts())['data'],
                array_column($channels, 'name', 'id'),
            ),
            default => InsightsCsv::daily($report->summary($team, $range, $only)['daily']),
        };

        return response()->streamDownload(function () use ($rows): void {
            $stream = fopen('php://output', 'w');

            if ($stream !== false) {
                InsightsCsv::write($stream, $rows);
                fclose($stream);
            }
        }, "zenister-insights-{$name}.csv", [
            'Content-Type' => 'text/csv; charset=UTF-8',
            'Cache-Control' => 'no-store',
        ]);
    }

    /**
     * "Refresh now": queue a sync for every channel that can be read (JSON).
     */
    public function refresh(Request $request, RequestInsightsSync $action): JsonResponse
    {
        Gate::authorize('workspace', TeamPermission::ExportInsights);

        return response()->json($action->handle($this->team($request)));
    }

    private function team(Request $request): Team
    {
        // EnsureTeamMembership has made the workspace in the URL the current one.
        return $request->user()->currentTeam ?? abort(403);
    }

    /**
     * A published post of this workspace with its days, or 404. A post
     * from before the plan's history is refused like a range would be.
     *
     * @return array<string, mixed>
     *
     * @throws HistoryLimitExceeded
     */
    private function postDetail(Team $team, InsightsReport $report, InsightsHistory $history, mixed $id): array
    {
        $timezone = ScheduleTime::zone($team);
        $earliest = $history->earliest($team, $timezone);
        $post = is_string($id) ? $report->post($team, $id, $earliest) : null;

        abort_if($post === null, 404);

        $published = is_string($post['published_at']) ? CarbonImmutable::parse($post['published_at'])->setTimezone($timezone)->format('Y-m-d') : null;

        if ($earliest !== null && $published !== null && $published < $earliest) {
            throw new HistoryLimitExceeded((int) $history->days($team), $earliest);
        }

        return $post;
    }

    private function range(Request $request, Team $team): DateRange
    {
        $text = fn (string $key): ?string => is_string($request->query($key)) ? $request->query($key) : null;

        return DateRange::resolve($text('range'), $text('from'), $text('to'), ScheduleTime::zone($team));
    }

    /**
     * The channel the address asks for, when it is one of this workspace's.
     *
     * @param  list<array<string, mixed>>  $channels
     */
    private function channelFilter(Request $request, array $channels): ?string
    {
        $id = $request->query('channel');

        return is_string($id) && in_array($id, array_column($channels, 'id'), true) ? $id : null;
    }
}
