<?php

namespace App\Actions\Channels;

use App\Audit\Audit;
use App\Entitlements\PlanEnforcement;
use App\Enums\ChannelStatus;
use App\Exceptions\PlanLimitReached;
use App\Models\Channel;

/**
 * Pause or resume a channel. While paused, posts due for it are held.
 *
 * This is also how the owner of a workspace that has more channels than
 * its plan allows chooses which ones to keep (PlanEnforcement): pause one
 * that is active, then resume one that was paused for the plan.
 */
class SetChannelPaused
{
    public function __construct(private PlanEnforcement $plan) {}

    /**
     * Only a healthy channel can be paused and only a paused one resumed;
     * a channel that needs a reconnect stays that way.
     *
     * @throws PlanLimitReached when resuming would put more channels in use than the plan allows.
     */
    public function handle(Channel $channel, bool $paused): bool
    {
        $from = $paused ? ChannelStatus::Active : ChannelStatus::Paused;

        if ($channel->status !== $from) {
            return false;
        }

        if (! $paused) {
            $this->plan->ensureCanResume($channel);
        }

        // Resuming by hand also clears a pause that was made for the plan.
        $channel->forceFill(['status' => $paused ? ChannelStatus::Paused : ChannelStatus::Active, 'status_reason' => null])->save();

        Audit::record($paused ? 'channel.paused' : 'channel.resumed', $channel, ['platform' => $channel->platform], $channel->team, $channel->name);

        return true;
    }
}
