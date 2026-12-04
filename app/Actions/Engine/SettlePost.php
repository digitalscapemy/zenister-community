<?php

namespace App\Actions\Engine;

use App\Audit\Audit;
use App\Enums\PostStatus;
use App\Enums\PostTargetStatus;
use App\Events\Posts\PostFailed;
use App\Events\Posts\PostPartiallyPublished;
use App\Events\Posts\PostPublished;
use App\Models\Post;
use App\Models\PostTarget;
use Illuminate\Support\Facades\DB;
use LogicException;

/**
 * The ONLY place a post's status is written. Locks the post, derives the
 * status from its targets (the product spec section 7.3), and records
 * `post.published` / `post.partially_published` / `post.failed` only when
 * the status really changed, so nothing is announced twice.
 *
 * Safe to call any number of times.
 */
class SettlePost
{
    public function handle(Post|string $post): ?Post
    {
        $id = $post instanceof Post ? $post->id : $post;

        return DB::transaction(function () use ($id) {
            $post = Post::withTrashed()->whereKey($id)->lockForUpdate()->first();

            if ($post === null) {
                return null;
            }

            $targets = PostTarget::query()
                ->where('post_id', $post->id)
                ->get(['id', 'status', 'scheduled_at', 'published_at']);

            $from = $post->status;
            $to = PostStatus::derive($targets->map(fn (PostTarget $target) => $target->status));

            if ($from !== $to && ! $from->canTransitionTo($to)) {
                // Derived, so it is written anyway: but it means a rule is missing.
                report(new LogicException("Post [{$post->id}] moved from {$from->value} to {$to->value}, which the state machine does not list."));
            }

            $scheduledAt = $targets
                ->filter(fn (PostTarget $target) => $target->status !== PostTargetStatus::Draft && $target->scheduled_at !== null)
                ->min('scheduled_at');

            $publishedAt = $targets
                ->filter(fn (PostTarget $target) => $target->status->isPublished() && $target->published_at !== null)
                ->min('published_at');

            $post->forceFill([
                'status' => $to,
                'scheduled_at' => $scheduledAt,
                'published_at' => $publishedAt,
                'schedule_mode' => $to === PostStatus::Draft ? 'draft' : $post->schedule_mode,
            ]);

            if ($post->isDirty()) {
                $post->save();
            }

            if ($from !== $to && ! $post->trashed()) {
                $this->announce($post, $to);
            }

            return $post;
        });
    }

    private function announce(Post $post, PostStatus $status): void
    {
        [$action, $event] = match ($status) {
            PostStatus::Published => ['post.published', new PostPublished($post->id, $post->team_id)],
            PostStatus::Partial => ['post.partially_published', new PostPartiallyPublished($post->id, $post->team_id)],
            PostStatus::Failed => ['post.failed', new PostFailed($post->id, $post->team_id)],
            default => [null, null],
        };

        if ($action === null) {
            return;
        }

        Audit::system($action, $post, team: $post->team);

        DB::afterCommit(fn () => event($event));
    }
}
