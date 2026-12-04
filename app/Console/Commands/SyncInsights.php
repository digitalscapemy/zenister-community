<?php

namespace App\Console\Commands;

use App\Entitlements\Entitlements;
use App\Entitlements\Feature;
use App\Enums\ChannelStatus;
use App\Insights\InsightsPolicy;
use App\Insights\MetricsSources;
use App\Jobs\Insights\SyncChannelInsightsJob;
use App\Models\Channel;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('insights:sync {--limit=500 : Most channels to queue in one run}')]
#[Description('Queue the daily insights sync for channels whose numbers are a day old')]
class SyncInsights extends Command
{
    /**
     * Runs hourly (routes/console.php), so syncs spread over the day and
     * every workspace day gets at least one, whatever its timezone.
     */
    public function handle(MetricsSources $sources, Entitlements $entitlements): int
    {
        $now = now();
        $syncedBefore = $now->copy()->subHours(InsightsPolicy::syncEveryHours());
        $triedBefore = $now->copy()->subMinutes(InsightsPolicy::retryAfterMinutes());

        $due = Channel::query()
            ->select('channels.*')
            ->leftJoin('insights_sync_states as state', 'state.channel_id', '=', 'channels.id')
            ->whereNull('channels.disconnected_at')
            ->whereIn('channels.status', [ChannelStatus::Active->value, ChannelStatus::Paused->value])
            ->whereIn('channels.platform', $sources->platforms())
            ->where(fn ($query) => $query->whereNull('state.last_synced_at')->orWhere('state.last_synced_at', '<=', $syncedBefore))
            ->where(fn ($query) => $query->whereNull('state.last_attempt_at')->orWhere('state.last_attempt_at', '<=', $triedBefore))
            ->where(fn ($query) => $query->whereNull('state.retry_at')->orWhere('state.retry_at', '<=', $now))
            ->orderBy('state.last_synced_at')
            ->limit((int) $this->option('limit'))
            ->with('team')
            ->get();

        $queued = 0;
        $allowed = [];

        foreach ($due as $channel) {
            $allowed[$channel->team_id] ??= $entitlements->for($channel->team)->allows(Feature::Insights);

            if (! $allowed[$channel->team_id] || $sources->availability($channel) !== MetricsSources::READY) {
                continue;
            }

            SyncChannelInsightsJob::dispatch($channel->id);
            $queued++;
        }

        $this->info("Queued {$queued} insights sync(s).");

        return self::SUCCESS;
    }
}
