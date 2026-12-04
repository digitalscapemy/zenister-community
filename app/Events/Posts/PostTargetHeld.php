<?php

namespace App\Events\Posts;

use Illuminate\Foundation\Events\Dispatchable;

/**
 * One target is waiting (channel needs a reconnect, is paused, ...) instead of going out.
 *
 * Carries IDs only, so it is safe to queue. For later webhooks and Flows.
 */
final class PostTargetHeld
{
    use Dispatchable;

    public function __construct(public string $targetId, public string $postId, public int $teamId) {}
}
