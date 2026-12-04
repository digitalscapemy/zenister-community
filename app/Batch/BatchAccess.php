<?php

namespace App\Batch;

use App\Enums\BatchStatus;
use App\Enums\TeamPermission;
use App\Models\BatchImport;
use App\Models\Team;
use App\Models\User;
use App\Posts\PostAccess;
use Illuminate\Auth\Access\AuthorizationException;

/**
 * What one member may do with batches in one workspace. It follows the
 * rules for posts (App\Posts\PostAccess, the product spec section 6):
 *
 *   Contributor  starts batches and works on their own
 *   Editor+      works on anyone's batch, and schedules
 *
 * A batch of another workspace is out of reach for everyone.
 */
final readonly class BatchAccess
{
    private function __construct(private PostAccess $posts) {}

    public static function for(User $user, Team $team): self
    {
        return new self(PostAccess::for($user, $team));
    }

    public function canCreate(): bool
    {
        return $this->posts->canDraft();
    }

    /**
     * See a batch and its rows.
     */
    public function canOpen(BatchImport $batch): bool
    {
        return $batch->team_id === $this->posts->team->id
            && $this->posts->canDraft()
            && ($batch->created_by === $this->posts->user->id || $this->posts->has(TeamPermission::ManageAnyDraft));
    }

    /**
     * Change the batch or its rows. Not while it is being scheduled.
     */
    public function canEdit(BatchImport $batch): bool
    {
        return $this->canOpen($batch) && $batch->status !== BatchStatus::Scheduling;
    }

    public function canSchedule(BatchImport $batch): bool
    {
        return $this->canOpen($batch) && $this->posts->canPublish();
    }

    /**
     * @throws AuthorizationException
     */
    public function authorize(bool $allowed, string $message = 'You are not allowed to do this in this workspace.'): void
    {
        $this->posts->authorize($allowed, $message);
    }
}
