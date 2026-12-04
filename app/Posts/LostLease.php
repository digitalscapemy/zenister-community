<?php

namespace App\Posts;

use RuntimeException;

/**
 * The publish job's lease on a target was taken over (it ran out and the
 * dispatcher claimed the target again). The job must stop without writing
 * anything more: the new owner resumes from the checkpoints.
 */
final class LostLease extends RuntimeException
{
    public function __construct()
    {
        parent::__construct('The lease on this target was taken over.');
    }
}
