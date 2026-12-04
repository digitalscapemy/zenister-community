<?php

namespace App\Actions\Posts;

use App\Actions\Engine\DispatchDueTargets;
use App\Actions\Engine\SettlePost;
use App\Actions\Engine\TargetHolds;
use App\Enums\HoldReason;
use App\Enums\PostTargetStatus;
use App\Exceptions\Posts\ChannelNeedsReconnect;
use App\Exceptions\Posts\InvalidPostState;
use App\Exceptions\Posts\PostValidationFailed;
use App\Models\Post;
use App\Models\PostTarget;
use App\Models\PublishStep;
use App\Models\User;
use App\Posts\PostAccess;
use App\Posts\PostQuota;
use App\Posts\PostValidator;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * "Retry" on a failed target: it is due now, with a fresh attempt budget.
 * Steps that already succeeded are kept, so a thread continues where it
 * stopped and nothing is uploaded or posted twice.
 *
 * A step whose outcome was unknown ("we're not sure this post went out")
 * runs again: pressing Retry is the person saying they checked.
 *
 * Also "Retry" on a target held because the platform refused Zenister's own
 * app (HoldReason::AppCredentials, e.g. X credits ran out): once that is
 * fixed nobody has to wait for the engine's next look. If it is still not
 * fixed, the publish just holds the target again.
 */
class RetryTarget
{
    public function __construct(
        private PostValidator $validator,
        private PostQuota $quota,
        private TargetHolds $holds,
        private SettlePost $settle,
        private DispatchDueTargets $dispatch,
    ) {}

    public function handle(User $actor, Post $post, PostTarget $target): Post
    {
        $team = $post->team;
        $access = PostAccess::for($actor, $team);
        $access->authorize($access->owns($post) && $access->canPublish());

        DB::transaction(function () use ($post, $target, $team) {
            $post = Post::query()->where('team_id', $team->id)->lockForUpdate()->findOrFail($post->id);
            $target = PostTarget::query()->where('post_id', $post->id)->with('channel')->findOrFail($target->id);

            if (! self::retryable($target)) {
                throw new InvalidPostState('Only a failed post can be tried again.');
            }

            if ($target->channel->disconnected_at !== null) {
                throw new InvalidPostState("{$target->channel->name} is no longer connected.");
            }

            if ($this->holds->reasonFor($target->channel) === HoldReason::ChannelReconnectRequired) {
                throw new ChannelNeedsReconnect($target->channel_id, $target->channel->name);
            }

            $report = $this->validator->validate($post, [$target]);

            if (! $report->valid()) {
                throw new PostValidationFailed($report);
            }

            // Whatever did not succeed is run again, including a step nobody could confirm.
            PublishStep::query()
                ->where('post_target_id', $target->id)
                ->where('status', '!=', PublishStep::SUCCEEDED)
                ->update(['status' => PublishStep::FAILED, 'finished_at' => now()]);

            $now = CarbonImmutable::now();
            $this->quota->reserve($team, $target, $target->scheduled_at ?? $now);

            $target->transitionTo(PostTargetStatus::Scheduled, [
                'scheduled_at' => $target->scheduled_at ?? $now,
                'due_at' => $now,
                'attempts' => 0,
                'hold_reason' => null,
                'held_at' => null,
                'processing_since' => null,
                'error_class' => null,
                'error_code' => null,
                'error_message' => null,
                'error_detail' => null,
                'notified_at' => null,
            ]);

            // A new incident: if it fails again the author hears about it again.
            PostTarget::query()->where('post_id', $post->id)->update(['notified_at' => null]);

            $this->settle->handle($post);
        });

        $this->dispatch->handle($post->id);

        return $post->refresh();
    }

    /**
     * Whether "Retry" applies to the target's state: failed, or held because
     * the platform refused Zenister's own app.
     */
    public static function retryable(PostTarget $target): bool
    {
        return $target->status === PostTargetStatus::Failed
            || ($target->isHeld() && $target->hold_reason === HoldReason::AppCredentials);
    }
}
