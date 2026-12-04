<?php

namespace App\Events\Posts;

use Illuminate\Foundation\Events\Dispatchable;

/**
 * One target failed for good; nothing more is tried by itself.
 *
 * Carries IDs only, so it is safe to queue. For later webhooks and Flows.
 */
final class PostTargetFailed
{
    use Dispatchable;

    public function __construct(public string $targetId, public string $postId, public int $teamId) {}
}
