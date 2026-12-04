<?php

namespace App\Events\Posts;

use Illuminate\Foundation\Events\Dispatchable;

/**
 * A post is done: some targets went out and some failed for good.
 *
 * Carries IDs only, so it is safe to queue. For later webhooks and Flows.
 */
final class PostPartiallyPublished
{
    use Dispatchable;

    public function __construct(public string $postId, public int $teamId) {}
}
