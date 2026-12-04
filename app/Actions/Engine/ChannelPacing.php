<?php

namespace App\Actions\Engine;

use App\Enums\HoldReason;
use App\Enums\PostTargetStatus;
use App\Models\Channel;
use App\Models\PostTarget;
use App\Posts\PublishingPolicy;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * How fast one channel may be posted to: a small gap between two posts, and
 * a cap per hour and per day (config/publishing.php, `min_gap` and `caps`).
 *
 * Asked for a target that is about to START, while its worker holds the
 * channel's publish lock, so nothing else is going out on the channel at
 * that moment. A target that is already under way (the platform is
 * processing its media, an upload is half done) is not asked again: it was
 * let through when it started.
 *
 * Caps are rolling windows over what really went out: targets of the
 * channel that are published, by their `published_at`, plus the ones a
 * platform is working on right now. Posts made with a test API key never
 * reach a platform and are not counted.
 */
class ChannelPacing
{
    private const WINDOWS = ['hour' => 3600, 'day' => 86400];

    /**
     * Why the target has to wait and until when, or null when it may go now.
     *
     * @return array{reason: HoldReason, until: CarbonImmutable}|null
     */
    public function waitFor(PostTarget $target, Channel $channel): ?array
    {
        if (! PublishingPolicy::pacing()) {
            return null;
        }

        $now = CarbonImmutable::now();
        $wait = null;

        $gap = PublishingPolicy::minGap($channel->platform);
        // Read again: another post may have gone out since the channel was loaded.
        $last = $gap > 0 ? DB::table('channels')->where('id', $channel->id)->value('last_published_at') : null;

        if ($last !== null) {
            $until = CarbonImmutable::parse((string) $last)->addSeconds($gap);

            if ($until->isAfter($now)) {
                $wait = ['reason' => HoldReason::ChannelBusy, 'until' => $until];
            }
        }

        foreach (PublishingPolicy::caps($channel->platform) as $window => $cap) {
            $until = $cap === null ? null : $this->roomAt($target, $channel, self::WINDOWS[$window], $cap, $now);

            if ($until !== null && ($wait === null || $until->isAfter($wait['until']))) {
                $wait = ['reason' => HoldReason::ChannelCapReached, 'until' => $until];
            }
        }

        return $wait;
    }

    /**
     * When the channel has room for one more post in the window, or null
     * when it has room now.
     */
    private function roomAt(PostTarget $target, Channel $channel, int $seconds, int $cap, CarbonImmutable $now): ?CarbonImmutable
    {
        $published = fn (): Builder => DB::table('post_targets')
            ->join('posts', 'posts.id', '=', 'post_targets.post_id')
            ->where('post_targets.channel_id', $channel->id)
            ->whereIn('post_targets.status', [PostTargetStatus::Published->value, PostTargetStatus::Removed->value])
            ->where('post_targets.published_at', '>', $now->subSeconds($seconds))
            ->where('posts.livemode', true);

        $underWay = DB::table('post_targets')
            ->where('channel_id', $channel->id)
            ->where('id', '!=', $target->id)
            ->whereIn('status', [PostTargetStatus::Publishing->value, PostTargetStatus::Processing->value])
            ->count();

        $count = $published()->count();
        $over = $count + $underWay - $cap;

        if ($over < 0) {
            return null;
        }

        // Room opens when the post that is `$over` places from the oldest leaves the window.
        $leaves = $over < $count
            ? $published()->orderBy('post_targets.published_at')->offset($over)->limit(1)->value('post_targets.published_at')
            : null;

        if ($leaves === null) {
            // Only posts that are still under way stand in the way (or the cap is zero): look again soon.
            return $now->addSeconds($cap === 0 ? $seconds : PublishingPolicy::channelLockRetry());
        }

        return CarbonImmutable::parse((string) $leaves)->addSeconds($seconds);
    }
}
