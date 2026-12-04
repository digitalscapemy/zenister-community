<?php

namespace App\Console\Commands;

use App\Actions\Insights\SyncChannelPosts;
use App\Entitlements\Entitlements;
use App\Entitlements\Feature;
use App\Enums\ChannelStatus;
use App\Insights\MetricsSources;
use App\Jobs\Insights\SyncChannelPostsJob;
use App\Models\Channel;
use App\Models\InsightsSyncState;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('insights:posts {--limit=200 : Most channels to queue in one run}')]
#[Description('Queue the full post history sync for channels that have work left')]
class SyncChannelPostHistory extends Command
{
    /**
     * Runs every five minutes (routes/console.php). A channel is queued
     * while its backfill is not done, it is time to look for new posts, or
     * some of its posts' numbers are due. Database only: the job calls the
     * platform.
     */
    public function handle(MetricsSources $sources, Entitlements $entitlements, SyncChannelPosts $sync): int
    {
        $now = now()->toImmutable();

        $limit = max(1, (int) $this->option('limit'));
        $queued = 0;
        $allowed = [];

        Channel::query()
            ->withoutGlobalScopes()
            ->whereNull('disconnected_at')
            ->whereIn('status', [ChannelStatus::Active->value, ChannelStatus::Paused->value])
            ->whereIn('platform', $sources->historyPlatforms())
            ->with('team')
            ->chunkById(200, function ($channels) use ($sources, $entitlements, $sync, $now, $limit, &$queued, &$allowed) {
                $states = InsightsSyncState::query()->withoutGlobalScopes()->whereIn('channel_id', $channels->pluck('id'))->get()->keyBy('channel_id');

                foreach ($channels as $channel) {
                    $allowed[$channel->team_id] ??= $entitlements->for($channel->team)->allows(Feature::Insights);
                    $state = $states->get($channel->id) ?? new InsightsSyncState(['channel_id' => $channel->id]);

                    if (! $allowed[$channel->team_id]
                        || $sources->availability($channel) !== MetricsSources::READY
                        || ($state->retry_at !== null && $state->retry_at->greaterThan($now))
                        || ! $sync->hasWork($channel, $state, $now)) {
                        continue;
                    }

                    SyncChannelPostsJob::dispatch($channel->id);

                    if (++$queued >= $limit) {
                        return false;
                    }
                }

                return true;
            });

        $this->info("Queued {$queued} post history sync(s).");

        return self::SUCCESS;
    }
}
