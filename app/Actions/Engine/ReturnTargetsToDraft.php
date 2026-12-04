<?php

namespace App\Actions\Engine;

use App\Enums\PostTargetStatus;
use App\Models\Channel;
use App\Models\PostTarget;
use App\Models\PublishStep;
use App\Models\Team;
use App\Posts\PostQuota;
use Illuminate\Support\Facades\DB;

/**
 * Takes scheduled or failed targets back to draft and gives their place in
 * the monthly post limit back. Used by "Move to draft", by editing a failed
 * post, by deleting a post, and when a channel is disconnected.
 *
 * A target the dispatcher already has is left alone: each row is moved by
 * an update that names the status it was read in.
 */
class ReturnTargetsToDraft
{
    public function __construct(
        private PostQuota $quota,
        private SettlePost $settle,
    ) {}

    /**
     * @param  iterable<PostTarget>  $targets
     * @return int How many targets became drafts.
     */
    public function handle(Team $team, iterable $targets): int
    {
        $moved = 0;

        foreach ($targets as $target) {
            if (! $target->status->canTransitionTo(PostTargetStatus::Draft)) {
                continue;
            }

            $moved += DB::transaction(function () use ($team, $target) {
                $updated = PostTarget::query()
                    ->whereKey($target->id)
                    ->where('status', $target->status->value)
                    ->update([
                        'status' => PostTargetStatus::Draft->value,
                        // A channel's own time is kept as part of the draft.
                        'scheduled_at' => $target->has_time_override ? $target->scheduled_at : null,
                        'due_at' => null,
                        'hold_reason' => null,
                        'held_at' => null,
                        'attempts' => 0,
                        'lease_token' => null,
                        'lease_expires_at' => null,
                        'claimed_at' => null,
                        'processing_since' => null,
                        'error_class' => null,
                        'error_code' => null,
                        'error_message' => null,
                        'error_detail' => null,
                        'usage_period' => null,
                        'notified_at' => null,
                        'updated_at' => now(),
                    ]);

                if ($updated !== 1) {
                    return 0;
                }

                $this->quota->release($team, $target);

                // The content may change before it is scheduled again: what was
                // uploaded or half done for the old content does not carry over.
                PublishStep::query()->where('post_target_id', $target->id)->delete();

                $target->refresh();

                return 1;
            });
        }

        return $moved;
    }

    /**
     * The channel was disconnected: its scheduled posts become drafts
     * (the product spec section 7.2).
     */
    public function forChannel(Channel $channel): int
    {
        $targets = PostTarget::query()
            ->where('channel_id', $channel->id)
            ->where('status', PostTargetStatus::Scheduled->value)
            ->get();

        $moved = $this->handle($channel->team, $targets);

        foreach ($targets->pluck('post_id')->unique() as $postId) {
            $this->settle->handle($postId);
        }

        return $moved;
    }
}
