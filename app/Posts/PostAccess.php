<?php

namespace App\Posts;

use App\Enums\PostStatus;
use App\Enums\TeamPermission;
use App\Models\Post;
use App\Models\Team;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;

/**
 * What one member may do with posts in one workspace. The matrix is
 * the product spec section 6:
 *
 *   Viewer       sees posts
 *   Contributor  writes, edits, duplicates and deletes their own drafts
 *   Editor+      edits any draft, and schedules, publishes, retries and
 *                deletes anything
 *
 * A user who is not a member of the workspace is allowed nothing, which is
 * also what keeps one workspace's posts out of another's reach.
 */
final readonly class PostAccess
{
    /**
     * @param  list<string>  $permissions
     */
    private function __construct(
        public User $user,
        public Team $team,
        private array $permissions,
    ) {}

    public static function for(User $user, Team $team): self
    {
        return new self($user, $team, $user->teamPermissionValues($team));
    }

    public function has(TeamPermission $permission): bool
    {
        return in_array($permission->value, $this->permissions, true);
    }

    public function canView(): bool
    {
        return $this->has(TeamPermission::ViewPosts);
    }

    public function canDraft(): bool
    {
        return $this->has(TeamPermission::DraftPosts);
    }

    /**
     * Schedule, reschedule, move to draft, publish now, retry.
     */
    public function canPublish(): bool
    {
        return $this->has(TeamPermission::PublishPosts);
    }

    /**
     * Edit a post's content. A draft: your own, or anyone's with "manage
     * any draft". Anything that has left draft: only who may publish.
     */
    public function canUpdate(Post $post): bool
    {
        if (! $this->owns($post)) {
            return false;
        }

        if ($post->status !== PostStatus::Draft) {
            return $this->canPublish();
        }

        return $this->canDraft() && ($post->author_id === $this->user->id || $this->has(TeamPermission::ManageAnyDraft));
    }

    public function canDelete(Post $post): bool
    {
        return $this->canUpdate($post);
    }

    /**
     * Duplicating makes a new draft of your own.
     */
    public function canDuplicate(Post $post): bool
    {
        return $this->owns($post) && $this->canView() && $this->canDraft();
    }

    public function owns(Post $post): bool
    {
        return $post->team_id === $this->team->id;
    }

    /**
     * @throws AuthorizationException
     */
    public function authorize(bool $allowed, string $message = 'You are not allowed to do this in this workspace.'): void
    {
        if (! $allowed) {
            throw new AuthorizationException($message);
        }
    }
}
