<?php

namespace App\Connectors\Runtime;

/**
 * One page of an account's posts, newest first, and the cursor of the next
 * (older) page. `next` is null once the first post the account ever made
 * is on this page.
 */
final readonly class PostPage
{
    /**
     * @param  list<RemotePost>  $posts
     */
    public function __construct(
        public array $posts,
        public ?string $next = null,
    ) {}
}
