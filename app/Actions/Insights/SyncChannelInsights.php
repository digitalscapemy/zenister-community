<?php

namespace App\Actions\Insights;

use App\Actions\Engine\RefreshChannelToken;
use App\Connectors\Contracts\MetricsSource;
use App\Connectors\Exceptions\PermanentError;
use App\Connectors\Manifest\MetricsProfile;
use App\Connectors\Runtime\ChannelContext;
use App\Connectors\Runtime\ConnectorException;
use App\Connectors\Runtime\ErrorKind;
use App\Connectors\Runtime\MetricSet;
use App\Entitlements\Entitlements;
use App\Entitlements\Feature;
use App\Enums\PostTargetStatus;
use App\Insights\InsightsPolicy;
use App\Insights\MetricsSources;
use App\Models\Channel;
use App\Models\InsightsSyncState;
use App\Models\PostTarget;
use App\Posts\ScheduleTime;
use App\Webhooks\WebhookEvents;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * Read one channel's numbers from its platform and store them. The daily
 * sync and "Refresh now" both end up here. See docs/ARCHITECTURE.md
 * section 7.2.
 *
 * What it writes, all keyed on the day in the workspace's timezone:
 *   - `channel_metrics_daily`: what the platform reports per day, for the
 *     days it may still correct (and, the first time, its history), plus
 *     today's follower count;
 *   - `post_metrics_daily`: today's totals of the channel's recent posts,
 *     copied to `post_targets.metrics_latest`;
 *   - for metrics a platform only reports per post, today's channel number
 *     is what the posts gained since their previous snapshot.
 *
 * Every write is an upsert on (owner, day), so running it twice in a day
 * gives the same rows. A failure is recorded on the sync state and never
 * thrown: the channel is picked up again by the next run.
 */
class SyncChannelInsights
{
    /** How far back a post's previous snapshot is looked for (days). */
    private const BASELINE_DAYS = 45;

    public function __construct(
        private MetricsSources $sources,
        private RefreshChannelToken $tokens,
        private Entitlements $entitlements,
    ) {}

    public function handle(Channel $channel, ?CarbonImmutable $now = null): InsightsSyncState
    {
        $now ??= CarbonImmutable::now();

        $state = InsightsSyncState::query()->firstOrNew(['channel_id' => $channel->id]);
        $state->forceFill(['team_id' => $channel->team_id, 'platform' => $channel->platform]);

        $availability = $this->sources->availability($channel);

        if ($availability !== MetricsSources::READY) {
            // Remembered only when a person can do something about it.
            if (in_array($availability, [MetricsSources::MISSING_SCOPE, MetricsSources::RECONNECT], true)) {
                $state->forceFill(['status' => $availability])->save();
            }

            return $state;
        }

        $source = $this->sources->enabled($channel->platform);

        if ($source === null || ! $this->entitlements->for($channel->team)->allows(Feature::Insights)) {
            return $state;
        }

        $profile = $source->metrics();
        $today = $now->setTimezone(ScheduleTime::zone($channel->team))->startOfDay();

        $state->forceFill(['last_attempt_at' => $now]);

        try {
            $ctx = $this->tokens->freshContext($channel);

            $this->syncChannel($channel, $source, $profile, $ctx, $this->firstDay($state, $profile, $today), $today, $now);
            $postsUpdated = $this->syncPosts($channel, $source, $profile, $ctx, $today, $now);
            $this->deriveFromPosts($channel, $profile, $today, $now);
        } catch (ConnectorException $e) {
            return $this->failed($state, $e, $now);
        }

        $state->forceFill([
            'status' => InsightsSyncState::OK,
            'last_synced_at' => $now,
            'retry_at' => null,
            'last_error' => null,
            'synced_through' => $today->format('Y-m-d'),
        ])->save();

        // Outbound webhook `insights.synced`. Never lets a webhook problem fail the sync.
        rescue(fn () => app(WebhookEvents::class)->insightsSynced($channel, $now, $postsUpdated));

        return $state;
    }

    /**
     * The first day to read: the platform's history the first time, later
     * only the days it may still correct.
     */
    private function firstDay(InsightsSyncState $state, MetricsProfile $profile, CarbonImmutable $today): CarbonImmutable
    {
        if ($profile->historyDays <= 0) {
            return $today;
        }

        if ($state->synced_through === null) {
            return $today->subDays(min($profile->historyDays, InsightsPolicy::backfillDays()));
        }

        $oldest = $today->subDays($profile->historyDays);
        $resume = CarbonImmutable::createFromFormat('!Y-m-d', substr($state->synced_through, 0, 10), $today->getTimezone());
        $resume = $resume instanceof CarbonImmutable ? $resume->subDays($profile->correctionDays) : $today;

        return match (true) {
            $resume->greaterThan($today) => $today,
            $resume->lessThan($oldest) => $oldest,
            default => $resume,
        };
    }

    /**
     * @throws ConnectorException
     */
    private function syncChannel(Channel $channel, MetricsSource $source, MetricsProfile $profile, ChannelContext $ctx, CarbonImmutable $from, CarbonImmutable $today, CarbonImmutable $now): void
    {
        $followers = null;
        $days = [];
        $span = max(1, $profile->maxRangeDays);

        for ($start = $from; $start->lessThanOrEqualTo($today); $start = $end->addDay()->startOfDay()) {
            $end = $start->addDays($span - 1)->startOfDay();
            $end = $end->greaterThan($today) ? $today : $end;

            $metrics = $source->channelMetrics($ctx, $start, $end);

            $followers ??= $metrics->followers;
            $days = [...$days, ...$metrics->days];
        }

        $base = ['channel_id' => $channel->id, 'team_id' => $channel->team_id, 'platform' => $channel->platform, 'synced_at' => $now];
        $empty = ['followers' => null, 'impressions' => null, 'reach' => null, 'engagement' => null, 'clicks' => null, 'breakdown' => null, 'is_final' => false];

        $firstKey = $from->format('Y-m-d');
        $todayKey = $today->format('Y-m-d');
        $finalBefore = $today->subDays($profile->correctionDays)->format('Y-m-d');
        $rows = [];

        foreach ($days as $day => $set) {
            if ($day < $firstKey || $day > $todayKey || $set->isEmpty()) {
                continue;
            }

            $rows[] = [
                ...$base, ...$empty,
                'day' => $day,
                'impressions' => $set->impressions,
                'reach' => $set->reach,
                'engagement' => $set->engagement,
                'clicks' => $set->clicks,
                'breakdown' => $set->breakdown === [] ? null : json_encode($set->breakdown),
                'is_final' => $day < $finalBefore,
            ];
        }

        // Only the columns the platform reports for a channel: followers and numbers added up from posts stay as they are.
        $reported = array_values(array_intersect(MetricsProfile::FLOWS, $profile->channel));

        foreach (array_chunk($rows, 200) as $chunk) {
            DB::table('channel_metrics_daily')->upsert($chunk, ['channel_id', 'day'], [...$reported, 'breakdown', 'is_final', 'synced_at']);
        }

        if ($followers !== null) {
            DB::table('channel_metrics_daily')->upsert(
                [[...$base, ...$empty, 'day' => $todayKey, 'followers' => $followers]],
                ['channel_id', 'day'],
                ['followers', 'synced_at'],
            );
        }
    }

    /**
     * Today's totals of the channel's recent posts.
     *
     * @throws ConnectorException
     */
    private function syncPosts(Channel $channel, MetricsSource $source, MetricsProfile $profile, ChannelContext $ctx, CarbonImmutable $today, CarbonImmutable $now): int
    {
        if ($profile->post === [] || $profile->postLimit <= 0) {
            return 0;
        }

        $targets = PostTarget::query()
            ->where('channel_id', $channel->id)
            ->where('status', PostTargetStatus::Published->value)
            ->whereNotNull('external_id')
            ->whereNull('removed_at')
            ->where('published_at', '>=', $now->subDays($profile->postWindowDays))
            // Posts made with a test API key were never really published.
            ->whereHas('post', fn ($query) => $query->where('livemode', true))
            ->orderByDesc('published_at')
            ->limit($profile->postLimit)
            ->get(['id', 'external_id']);

        $todayKey = $today->format('Y-m-d');
        $updated = 0;

        foreach ($targets->chunk(max(1, $profile->postBatch)) as $chunk) {
            $byExternal = $chunk->pluck('id', 'external_id')->all();
            $rows = [];

            foreach ($this->readPosts($source, $ctx, array_map('strval', array_keys($byExternal))) as $externalId => $set) {
                $targetId = $byExternal[$externalId] ?? null;

                if ($targetId === null || $set->isEmpty()) {
                    continue;
                }

                $breakdown = $set->breakdown === [] ? null : json_encode($set->breakdown);

                $rows[] = [
                    'post_target_id' => $targetId,
                    'day' => $todayKey,
                    'team_id' => $channel->team_id,
                    'channel_id' => $channel->id,
                    ...$set->toArray(),
                    'breakdown' => $breakdown,
                    'synced_at' => $now,
                ];

                DB::table('post_targets')->where('id', $targetId)->update([
                    'metrics_latest' => json_encode([...$set->toArray(), 'breakdown' => $set->breakdown]),
                    'metrics_synced_at' => $now,
                ]);

                // The full post history keeps the same numbers, so it does not read this post again.
                DB::table('channel_posts')->where('channel_id', $channel->id)->where('external_id', (string) $externalId)->update([
                    ...SyncChannelPosts::columns($set),
                    'post_target_id' => $targetId,
                    'metrics_synced_at' => $now,
                    'updated_at' => $now,
                ]);
            }

            if ($rows !== []) {
                DB::table('post_metrics_daily')->upsert(
                    $rows,
                    ['post_target_id', 'day'],
                    ['impressions', 'reach', 'engagement', 'clicks', 'video_views', 'breakdown', 'synced_at'],
                );

                $updated += count($rows);
            }
        }

        return $updated;
    }

    /**
     * One call for the batch. When the platform refuses the whole batch
     * for good (one post it no longer knows is enough for some), each post
     * is asked for on its own and the ones it refuses are left out.
     *
     * @param  list<string>  $externalIds
     * @return array<string, MetricSet>
     *
     * @throws ConnectorException
     */
    private function readPosts(MetricsSource $source, ChannelContext $ctx, array $externalIds): array
    {
        try {
            return $source->postMetrics($ctx, $externalIds);
        } catch (PermanentError $e) {
            if ($e->reason === 'permission_missing') {
                throw $e;
            }
        }

        if (count($externalIds) === 1) {
            return [];
        }

        $metrics = [];

        foreach ($externalIds as $externalId) {
            try {
                $metrics = [...$metrics, ...$source->postMetrics($ctx, [$externalId])];
            } catch (PermanentError $e) {
                if ($e->reason === 'permission_missing') {
                    throw $e;
                }
            }
        }

        return $metrics;
    }

    /**
     * The channel's number for today, for metrics the platform only
     * reports per post: what each post gained since its previous snapshot.
     * A post seen for the first time counts in full only when it went out
     * today; an older one has no "before" to compare with and adds nothing.
     */
    private function deriveFromPosts(Channel $channel, MetricsProfile $profile, CarbonImmutable $today, CarbonImmutable $now): void
    {
        $metrics = $profile->derived();

        if ($metrics === []) {
            return;
        }

        $todayKey = $today->format('Y-m-d');

        $current = DB::table('post_metrics_daily')->where('channel_id', $channel->id)->where('day', $todayKey)->get();

        if ($current->isEmpty()) {
            return;
        }

        $ids = $current->pluck('post_target_id')->all();

        $earlier = DB::table('post_metrics_daily')
            ->whereIn('post_target_id', $ids)
            ->where('day', '<', $todayKey)
            ->where('day', '>=', $today->subDays(self::BASELINE_DAYS)->format('Y-m-d'))
            ->orderByDesc('day')
            ->get()
            ->unique('post_target_id')
            ->keyBy('post_target_id');

        $publishedToday = PostTarget::query()->whereIn('id', $ids)->where('published_at', '>=', $today->utc())->pluck('id')->flip();
        $values = array_fill_keys($metrics, null);

        foreach ($current as $row) {
            foreach ($metrics as $metric) {
                if ($row->{$metric} === null) {
                    continue;
                }

                $before = match (true) {
                    $earlier->has($row->post_target_id) => $earlier->get($row->post_target_id)->{$metric},
                    $publishedToday->has($row->post_target_id) => 0,
                    default => null,
                };

                if ($before !== null) {
                    $values[$metric] = ($values[$metric] ?? 0) + max(0, (int) $row->{$metric} - (int) $before);
                }
            }
        }

        DB::table('channel_metrics_daily')->upsert(
            [[
                'channel_id' => $channel->id, 'day' => $todayKey, 'team_id' => $channel->team_id, 'platform' => $channel->platform,
                'followers' => null, 'impressions' => null, 'reach' => null, 'engagement' => null, 'clicks' => null,
                'breakdown' => null, 'is_final' => false, 'synced_at' => $now,
                ...$values,
            ]],
            ['channel_id', 'day'],
            [...$metrics, 'synced_at'],
        );
    }

    /**
     * Note what went wrong. A missing permission means "reconnect to
     * enable insights"; a rate limit sets when the platform may be asked
     * again. The channel's own status is left to the health check.
     */
    private function failed(InsightsSyncState $state, ConnectorException $e, CarbonImmutable $now): InsightsSyncState
    {
        $status = match (true) {
            $e->reason === 'permission_missing' => InsightsSyncState::MISSING_SCOPE,
            $e->kind === ErrorKind::Auth => InsightsSyncState::RECONNECT,
            $e->kind === ErrorKind::RateLimited => InsightsSyncState::RATE_LIMITED,
            default => InsightsSyncState::FAILED,
        };

        $state->forceFill([
            'status' => $status,
            'last_error' => $e->getMessage(),
            'retry_at' => $e->kind === ErrorKind::RateLimited
                ? $now->addSeconds(max(60, $e->retryAfter ?? InsightsPolicy::rateLimitDefaultWait()))
                : null,
        ])->save();

        return $state;
    }
}
