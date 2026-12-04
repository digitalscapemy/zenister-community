<?php

namespace App\Actions\Insights;

use App\Entitlements\Entitlements;
use App\Entitlements\Feature;
use App\Exceptions\FeatureNotInPlan;
use App\Insights\InsightsPolicy;
use App\Insights\MetricsSources;
use App\Jobs\Insights\SyncChannelInsightsJob;
use App\Models\Channel;
use App\Models\InsightsSyncState;
use App\Models\Team;
use Carbon\CarbonImmutable;

/**
 * "Refresh now": queue a sync for the workspace's channels (or one of
 * them). Each channel at most once per cooldown, and never while its
 * platform asked us to wait, so a button cannot burn a platform quota.
 */
class RequestInsightsSync
{
    public function __construct(
        private MetricsSources $sources,
        private Entitlements $entitlements,
    ) {}

    /**
     * @return array{queued: int, waiting: int} Channels a sync was queued for, and channels that were refreshed too recently.
     *
     * @throws FeatureNotInPlan
     */
    public function handle(Team $team, ?Channel $only = null, ?CarbonImmutable $now = null): array
    {
        $this->entitlements->for($team)->ensureFeature(Feature::Insights);

        $now ??= CarbonImmutable::now();
        $recently = $now->subSeconds(InsightsPolicy::refreshCooldown());

        $channels = Channel::query()
            ->where('team_id', $team->id)
            ->connected()
            ->when($only !== null, fn ($query) => $query->whereKey($only?->id))
            ->get();

        $states = InsightsSyncState::query()->whereIn('channel_id', $channels->modelKeys())->get()->keyBy('channel_id');
        $result = ['queued' => 0, 'waiting' => 0];

        foreach ($channels as $channel) {
            if ($this->sources->availability($channel) !== MetricsSources::READY) {
                continue;
            }

            $state = $states->get($channel->id) ?? new InsightsSyncState(['channel_id' => $channel->id, 'team_id' => $team->id, 'platform' => $channel->platform]);

            if (($state->requested_at !== null && $state->requested_at->greaterThan($recently)) || ($state->retry_at !== null && $state->retry_at->greaterThan($now))) {
                $result['waiting']++;

                continue;
            }

            $state->forceFill(['requested_at' => $now])->save();

            SyncChannelInsightsJob::dispatch($channel->id);

            $result['queued']++;
        }

        return $result;
    }
}
