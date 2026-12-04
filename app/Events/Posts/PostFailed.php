<?php

namespace App\Events\Posts;

use Illuminate\Foundation\Events\Dispatchable;

/**
 * Every target of a post failed for good.
 *
 * Carries IDs only, so it is safe to queue. For later webhooks and Flows.
 */
final class PostFailed
{
    use Dispatchable;

    public function __construct(public string $postId, public int $teamId) {}
}
