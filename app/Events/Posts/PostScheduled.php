<?php

namespace App\Events\Posts;

use Illuminate\Foundation\Events\Dispatchable;

/**
 * A post left draft: at least one of its targets now has a time.
 *
 * Carries IDs only, so it is safe to queue. For later webhooks and Flows.
 */
final class PostScheduled
{
    use Dispatchable;

    public function __construct(public string $postId, public int $teamId) {}
}
