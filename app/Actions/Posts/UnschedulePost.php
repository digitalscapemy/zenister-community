<?php

namespace App\Actions\Posts;

use App\Actions\Engine\ReturnTargetsToDraft;
use App\Actions\Engine\SettlePost;
use App\Audit\Audit;
use App\Enums\PostTargetStatus;
use App\Events\Posts\PostUnscheduled;
use App\Exceptions\Posts\InvalidPostState;
use App\Models\Post;
use App\Models\PostSeries;
use App\Models\PostTarget;
use App\Models\User;
use App\Posts\PostAccess;
use Illuminate\Support\Facades\DB;

/**
 * "Move to draft": scheduled (and failed) targets go back to draft and
 * their place in the monthly post limit is given back. Targets that went
 * out stay as they are.
 */
class UnschedulePost
{
    public function __construct(
        private ReturnTargetsToDraft $toDraft,
        private SettlePost $settle,
    ) {}

    public function handle(User $actor, Post $post): Post
    {
        $team = $post->team;
        $access = PostAccess::for($actor, $team);
        $access->authorize($access->owns($post) && $access->canPublish());

        return DB::transaction(function () use ($actor, $post, $team) {
            $post = Post::query()->where('team_id', $team->id)->lockForUpdate()->findOrFail($post->id);
            $targets = $post->targets()->get();

            if ($targets->contains(fn (PostTarget $target) => $target->status->isInFlight())) {
                throw new InvalidPostState('This post is being published right now and cannot be moved to draft.');
            }

            $moved = $this->toDraft->handle($team, $targets->filter(
                fn (PostTarget $target) => in_array($target->status, [PostTargetStatus::Scheduled, PostTargetStatus::Failed], true),
            ));

            if ($moved === 0) {
                throw new InvalidPostState('Nothing on this post is scheduled.');
            }

            $post = $this->settle->handle($post) ?? $post;

            // An occurrence of a repeating post unscheduled by hand no longer follows its series.
            PostSeries::touchedByHand($post);

            Audit::record('post.unscheduled', $post, ['targets' => $moved], $team, actor: $actor);

            DB::afterCommit(fn () => event(new PostUnscheduled($post->id, $post->team_id)));

            return $post->refresh();
        });
    }
}
