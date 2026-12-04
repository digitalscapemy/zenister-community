<?php

namespace App\Actions\Insights;

use App\Actions\Engine\RefreshChannelToken;
use App\Connectors\Contracts\PostHistorySource;
use App\Connectors\Exceptions\PermanentError;
use App\Connectors\Runtime\ChannelContext;
use App\Connectors\Runtime\ConnectorException;
use App\Connectors\Runtime\ErrorKind;
use App\Connectors\Runtime\MetricSet;
use App\Connectors\Runtime\RemotePost;
use App\Entitlements\Entitlements;
use App\Entitlements\Feature;
use App\Insights\InsightsPolicy;
use App\Insights\MetricsSources;
use App\Models\Channel;
use App\Models\ChannelPost;
use App\Models\InsightsSyncState;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Keep every post of a channel and its numbers: read
 * the account's whole history once, then look for new posts hourly, read
 * the numbers of young posts hourly and of old ones weekly.
 *
 * One run does as much as fits in `insights.history.budget_seconds` and
 * leaves the rest for the next run (`insights:posts`, every five minutes),
 * so a profile with thousands of posts fills in over a few hours without
 * a long job. The order within a run:
 *
 *   1. the backfill, one page after another, until the first post is read;
 *      once it is done, the newest pages, for posts made since;
 *   2. numbers of hot posts (younger than `hot_days`) older than `hot_every_minutes`;
 *   3. numbers of posts that have none yet;
 *   4. numbers of older posts that are `cold_every_days` old.
 *
 * Reposts have no numbers of their own and are only listed. A failure is
 * written on the sync state and never thrown; a rate limit sets `retry_at`,
 * which the daily insights sync also respects (it is the same platform quota).
 */
class SyncChannelPosts
{
    /** Posts asked for in one query of the numbers step. */
    private const CHUNK = 50;

    private float $deadline = 0.0;

    public function __construct(
        private MetricsSources $sources,
        private RefreshChannelToken $tokens,
        private Entitlements $entitlements,
    ) {}

    /**
     * @return bool Whether work is left for the next run.
     */
    public function handle(Channel $channel, ?CarbonImmutable $now = null): bool
    {
        $now ??= CarbonImmutable::now();

        $source = $this->sources->enabled($channel->platform);

        if (! $source instanceof PostHistorySource
            || $this->sources->availability($channel) !== MetricsSources::READY
            || ! $this->entitlements->for($channel->team)->allows(Feature::Insights)) {
            return false;
        }

        $state = InsightsSyncState::query()->firstOrNew(['channel_id' => $channel->id]);
        $state->forceFill(['team_id' => $channel->team_id, 'platform' => $channel->platform]);

        if ($state->retry_at !== null && $state->retry_at->greaterThan($now)) {
            return true;
        }

        if (! $this->hasWork($channel, $state, $now)) {
            return false;
        }

        $this->deadline = microtime(true) + max(1, (int) config('insights.history.budget_seconds', 50));

        try {
            $ctx = $this->tokens->freshContext($channel);

            $state->history_completed_at === null
                ? $this->backfill($channel, $source, $ctx, $state, $now)
                : $this->checkNew($channel, $source, $ctx, $state, $now);

            foreach ($this->numberSteps($now) as $step) {
                $this->readNumbers($channel, $source, $ctx, $step, $now);
            }
        } catch (ConnectorException $e) {
            $this->failed($state, $e, $now);

            return $e->kind === ErrorKind::RateLimited;
        }

        $state->forceFill(['history_error' => null])->save();

        return $this->hasWork($channel, $state, $now);
    }

    /**
     * Whether a run would do anything. Database only, no platform call.
     */
    public function hasWork(Channel $channel, InsightsSyncState $state, CarbonImmutable $now): bool
    {
        if ($state->history_completed_at === null) {
            return true;
        }

        if ($this->checkDue($state, $now)) {
            return true;
        }

        foreach ($this->numberSteps($now) as $step) {
            if ($step($this->candidates($channel))->exists()) {
                return true;
            }
        }

        return false;
    }

    /**
     * Page through the history from where the last run stopped.
     *
     * @throws ConnectorException
     */
    private function backfill(Channel $channel, PostHistorySource $source, ChannelContext $ctx, InsightsSyncState $state, CarbonImmutable $now): void
    {
        if ($state->history_started_at === null) {
            $state->forceFill(['history_started_at' => $now])->save();
        }

        while ($this->timeLeft()) {
            $cursor = $state->history_cursor;
            $page = $source->listPosts($ctx, $cursor === null || $cursor === '' ? null : $cursor);

            $this->store($channel, $page->posts, $now);

            if ($page->next === null) {
                $state->forceFill(['history_cursor' => null, 'history_completed_at' => $now, 'history_checked_at' => $now])->save();

                return;
            }

            $state->forceFill(['history_cursor' => $page->next])->save();
        }
    }

    /**
     * Read the newest pages until one holds a post that is already stored.
     *
     * @throws ConnectorException
     */
    private function checkNew(Channel $channel, PostHistorySource $source, ChannelContext $ctx, InsightsSyncState $state, CarbonImmutable $now): void
    {
        if (! $this->checkDue($state, $now)) {
            return;
        }

        $cursor = null;

        for ($page = 0; $page < max(1, (int) config('insights.history.check_pages', 3)); $page++) {
            $result = $source->listPosts($ctx, $cursor);
            $ids = array_map(fn (RemotePost $post) => $post->externalId, $result->posts);
            $known = $ids === [] ? 0 : DB::table('channel_posts')->where('channel_id', $channel->id)->whereIn('external_id', $ids)->count();

            $this->store($channel, $result->posts, $now);

            if ($known > 0 || $result->next === null || ! $this->timeLeft()) {
                break;
            }

            $cursor = $result->next;
        }

        $state->forceFill(['history_checked_at' => $now])->save();
    }

    /**
     * Upsert a page of posts. Their numbers are left as they are; a post
     * that went out through Zenister is linked to its target.
     *
     * @param  list<RemotePost>  $posts
     */
    private function store(Channel $channel, array $posts, CarbonImmutable $now): void
    {
        if ($posts === []) {
            return;
        }

        $targets = DB::table('post_targets')
            ->where('channel_id', $channel->id)
            ->whereIn('external_id', array_map(fn (RemotePost $post) => $post->externalId, $posts))
            ->pluck('id', 'external_id');

        $rows = array_map(fn (RemotePost $post) => [
            'id' => (string) Str::uuid7(),
            'team_id' => $channel->team_id,
            'channel_id' => $channel->id,
            'platform' => $channel->platform,
            'external_id' => $post->externalId,
            'post_target_id' => $targets[$post->externalId] ?? null,
            'kind' => $post->kind,
            'media_type' => $post->mediaType,
            'text' => $post->text,
            'permalink' => $post->permalink,
            'published_at' => $post->publishedAt,
            'created_at' => $now,
            'updated_at' => $now,
        ], $posts);

        DB::table('channel_posts')->upsert(
            $rows,
            ['channel_id', 'external_id'],
            ['post_target_id', 'kind', 'media_type', 'text', 'permalink', 'published_at', 'updated_at'],
        );
    }

    /**
     * The queries for the posts whose numbers are due, in the order they are read.
     *
     * @return list<callable(Builder<ChannelPost>): Builder<ChannelPost>>
     */
    private function numberSteps(CarbonImmutable $now): array
    {
        $hotSince = $now->subDays(max(1, (int) config('insights.history.hot_days', 30)));
        $hotBefore = $now->subMinutes(max(1, (int) config('insights.history.hot_every_minutes', 60)));
        $coldBefore = $now->subDays(max(1, (int) config('insights.history.cold_every_days', 7)));

        return [
            fn ($query) => $query->where('published_at', '>=', $hotSince)
                ->where(fn ($q) => $q->whereNull('metrics_synced_at')->orWhere('metrics_synced_at', '<=', $hotBefore))
                ->orderByDesc('published_at'),
            fn ($query) => $query->whereNull('metrics_synced_at')->orderByDesc('published_at'),
            fn ($query) => $query->where('metrics_synced_at', '<=', $coldBefore)->orderBy('metrics_synced_at'),
        ];
    }

    /**
     * @return Builder<ChannelPost>
     */
    private function candidates(Channel $channel)
    {
        return ChannelPost::query()
            ->withoutGlobalScopes()
            ->where('channel_id', $channel->id)
            ->where('kind', '!=', 'repost');
    }

    /**
     * Read and store the numbers of the posts one step picks, until the
     * step has none left or time is up.
     *
     * @param  callable(Builder<ChannelPost>): Builder<ChannelPost>  $step
     *
     * @throws ConnectorException
     */
    private function readNumbers(Channel $channel, PostHistorySource $source, ChannelContext $ctx, callable $step, CarbonImmutable $now): void
    {
        $batch = max(1, $source->metrics()->postBatch);

        while ($this->timeLeft()) {
            $ids = $step($this->candidates($channel))->limit(self::CHUNK)->pluck('external_id')->map(fn ($id) => (string) $id)->all();

            if ($ids === []) {
                return;
            }

            foreach (array_chunk($ids, $batch) as $chunk) {
                if (! $this->timeLeft()) {
                    return;
                }

                $sets = $this->readPosts($source, $ctx, $chunk);

                foreach ($chunk as $externalId) {
                    $this->saveNumbers($channel, $externalId, $sets[$externalId] ?? null, $now);
                }
            }
        }
    }

    /**
     * One call for the batch; when the platform refuses it for good, each
     * post on its own, and the ones it refuses are left without numbers.
     *
     * @param  list<string>  $externalIds
     * @return array<string, MetricSet>
     *
     * @throws ConnectorException
     */
    private function readPosts(PostHistorySource $source, ChannelContext $ctx, array $externalIds): array
    {
        try {
            return $source->postMetrics($ctx, $externalIds);
        } catch (PermanentError $e) {
            if ($e->reason === 'permission_missing') {
                throw $e;
            }
        }

        $metrics = [];

        foreach (count($externalIds) === 1 ? [] : $externalIds as $externalId) {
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
     * A post the platform gave nothing for is still marked as read, so it
     * is asked for again only when its turn comes round.
     */
    private function saveNumbers(Channel $channel, string $externalId, ?MetricSet $set, CarbonImmutable $now): void
    {
        $values = $set === null || $set->isEmpty() ? [] : self::columns($set);

        DB::table('channel_posts')
            ->where('channel_id', $channel->id)
            ->where('external_id', $externalId)
            ->update([...$values, 'metrics_synced_at' => $now, 'updated_at' => $now]);
    }

    /**
     * The columns of `channel_posts` a set of numbers fills. Shared with the
     * daily sync, which reads Zenister's own posts and copies them here.
     *
     * @return array<string, mixed>
     */
    public static function columns(MetricSet $set): array
    {
        return [
            ...$set->toArray(),
            'likes' => $set->breakdown['likes'] ?? null,
            'comments' => $set->breakdown['comments'] ?? null,
            'shares' => $set->breakdown['shares'] ?? null,
            'breakdown' => $set->breakdown === [] ? null : json_encode($set->breakdown),
        ];
    }

    private function failed(InsightsSyncState $state, ConnectorException $e, CarbonImmutable $now): void
    {
        $state->forceFill([
            'history_error' => $e->getMessage(),
            'retry_at' => $e->kind === ErrorKind::RateLimited
                ? $now->addSeconds(max(60, $e->retryAfter ?? InsightsPolicy::rateLimitDefaultWait()))
                : $state->retry_at,
        ])->save();
    }

    private function timeLeft(): bool
    {
        return microtime(true) < $this->deadline;
    }

    private function checkDue(InsightsSyncState $state, CarbonImmutable $now): bool
    {
        $every = max(1, (int) config('insights.history.check_every_minutes', 60));

        return $state->history_checked_at === null || $state->history_checked_at->lessThanOrEqualTo($now->subMinutes($every));
    }
}
