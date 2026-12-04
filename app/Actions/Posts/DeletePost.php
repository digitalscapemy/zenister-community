<?php

namespace App\Actions\Posts;

use App\Actions\Engine\ReturnTargetsToDraft;
use App\Audit\Audit;
use App\Events\Posts\PostDeleted;
use App\Exceptions\Posts\InvalidPostState;
use App\Models\Post;
use App\Models\PostTarget;
use App\Models\User;
use App\Posts\PostAccess;
use Illuminate\Support\Facades\DB;

/**
 * Delete a post from Zenister. What is already on a platform stays there
 * (docs/API.md, E22). A draft: its author, or anyone who may manage any
 * draft. Anything scheduled or published: only who may publish. Never while
 * a target is being published.
 *
 * Targets that had not gone out give their place in the monthly limit back.
 */
class DeletePost
{
    public function __construct(private ReturnTargetsToDraft $toDraft) {}

    public function handle(User $actor, Post $post): void
    {
        $team = $post->team;
        $access = PostAccess::for($actor, $team);
        $access->authorize($access->canDelete($post));

        DB::transaction(function () use ($actor, $post, $team) {
            $post = Post::query()->where('team_id', $team->id)->lockForUpdate()->findOrFail($post->id);
            $targets = $post->targets()->get();

            if ($targets->contains(fn (PostTarget $target) => $target->status->isInFlight())) {
                throw new InvalidPostState('This post is being published right now and cannot be deleted.');
            }

            $status = $post->status->value;

            $this->toDraft->handle($team, $targets);

            $post->delete();

            Audit::record('post.deleted', $post, ['status' => $status, 'targets' => $targets->count()], $team, actor: $actor);

            DB::afterCommit(fn () => event(new PostDeleted($post->id, $post->team_id)));
        });
    }
}
