<?php

namespace App\Events\Posts;

use Illuminate\Foundation\Events\Dispatchable;

/**
 * A scheduled post was moved back to draft.
 *
 * Carries IDs only, so it is safe to queue. For later webhooks and Flows.
 */
final class PostUnscheduled
{
    use Dispatchable;

    public function __construct(public string $postId, public int $teamId) {}
}
