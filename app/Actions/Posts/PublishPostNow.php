<?php

namespace App\Actions\Posts;

use App\Models\Post;
use App\Models\User;

/**
 * "Publish now": the draft and scheduled targets of a post are due this
 * moment. The same path as scheduling, so the same validation, limits and
 * permissions apply; the dispatcher is run for the post right away.
 */
class PublishPostNow
{
    public function __construct(private SchedulePost $schedule) {}

    public function handle(User $actor, Post $post): Post
    {
        return $this->schedule->handle($actor, $post);
    }
}
