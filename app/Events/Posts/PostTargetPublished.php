<?php

namespace App\Events\Posts;

use Illuminate\Foundation\Events\Dispatchable;

/**
 * One target went out: the post is live on that channel.
 *
 * Carries IDs only, so it is safe to queue. For later webhooks and Flows.
 */
final class PostTargetPublished
{
    use Dispatchable;

    public function __construct(public string $targetId, public string $postId, public int $teamId) {}
}
