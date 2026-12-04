<?php

namespace App\Actions\Inbox;

use App\Entitlements\Entitlements;
use App\Entitlements\Feature;
use App\Enums\ChannelStatus;
use App\Inbox\InboxSources;
use App\Jobs\Inbox\SyncInboxJob;
use App\Models\Channel;
use App\Models\InboxSyncState;
use App\Models\Team;
use Illuminate\Support\Collection;

/**
 * Find the pulls that are due and queue a job for each. The clock of the
 * inbox, run every minute by `inbox:sync`; also what "Refresh" on the
 * Inbox screen calls for one workspace.
 *
 * A pull is due when its state says so (`next_sync_at`), or when the
 * channel has never been pulled. Queuing moves `next_sync_at` a little
 * ahead, so the next minute does not queue the same pull again.
 */
class QueueInboxSyncs
{
    /** How long a queued pull is left alone before it is queued again. */
    private const CLAIM_SECONDS = 120;

    public function __construct(
        private InboxSources $sources,
        private Entitlements $entitlements,
    ) {}

    /**
     * @param  Team|null  $team  Only this workspace.
     * @param  bool  $force  Queue every pull, due or not.
     * @param  string|null  $channelId  Only this channel.
     * @return int How many pulls were queued.
     */
    public function handle(?Team $team = null, bool $force = false, ?string $channelId = null): int
    {
        $platforms = array_values(array_filter(
            $this->sources->enabledPlatforms(),
            fn (string $platform) => $this->sources->manifest($platform)?->polling === true,
        ));

        if ($platforms === []) {
            return 0;
        }

        $queued = 0;

        Channel::query()
            ->connected()
            ->whereIn('status', [ChannelStatus::Active->value, ChannelStatus::Paused->value])
            ->whereIn('platform', $platforms)
            ->when($team !== null, fn ($query) => $query->where('team_id', $team?->id))
            ->when($channelId !== null, fn ($query) => $query->whereKey($channelId))
            ->with('team')
            ->chunkById(200, function (Collection $channels) use (&$queued, $force) {
                $states = InboxSyncState::query()
                    ->whereIn('channel_id', $channels->modelKeys())
                    ->get()
                    ->groupBy('channel_id');

                foreach ($channels as $channel) {
                    // No inbox in the plan, or the plan does not offer this platform: left alone, quietly.
                    if (! $this->entitlements->for($channel->team)->allows(Feature::Inbox) || ! $this->sources->inPlan($channel)) {
                        continue;
                    }

                    foreach ($this->sources->kindsFor($channel) as $kind) {
                        $state = $states->get($channel->id)?->firstWhere('stream', $kind->value);

                        if (! $force && $state?->next_sync_at !== null && $state->next_sync_at->isFuture()) {
                            continue;
                        }

                        $state ??= InboxSyncState::query()->firstOrCreate(['channel_id' => $channel->id, 'stream' => $kind->value]);
                        $state->forceFill(['next_sync_at' => now()->addSeconds(self::CLAIM_SECONDS)])->save();

                        SyncInboxJob::dispatch($channel->id, $kind->value);
                        $queued++;
                    }
                }
            });

        return $queued;
    }
}
