<?php

namespace App\Exceptions\Posts;

/**
 * The post was saved by someone else (or another tab) since it was loaded (409).
 */
class StaleRevision extends PostException
{
    public function __construct(public readonly int $current)
    {
        parent::__construct('This post was changed somewhere else. Reload it to continue.');
    }

    public function errorCode(): string
    {
        return 'stale_revision';
    }

    public function context(): array
    {
        return ['revision' => $this->current];
    }
}
