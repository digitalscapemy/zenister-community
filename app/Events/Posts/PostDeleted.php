<?php

namespace App\Events\Posts;

use Illuminate\Foundation\Events\Dispatchable;

/**
 * A post was deleted from Zenister (what is already on a platform stays there).
 *
 * Carries IDs only, so it is safe to queue. For later webhooks and Flows.
 */
final class PostDeleted
{
    use Dispatchable;

    public function __construct(public string $postId, public int $teamId) {}
}
