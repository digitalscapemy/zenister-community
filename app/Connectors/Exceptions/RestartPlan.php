<?php

namespace App\Connectors\Exceptions;

/**
 * Something an earlier, checkpointed step made on the platform is gone (an
 * upload session that ran out, a prepared container that expired), so
 * running the current step again can never work. The engine throws away
 * the checkpoint from `$fromStep` onward and runs the plan again from
 * there.
 *
 * The engine bounds this (config `publishing.max_plan_restarts`) and never
 * throws away a step that may have created the public post. When it cannot
 * or may no longer restart, this is an ordinary permanent failure with the
 * message given here, so write it for the person: say that nothing was
 * posted.
 */
class RestartPlan extends PermanentError
{
    /**
     * @param  string  $fromStep  Key of the plan step to run again first (the one that opened the session). It and every step after it lose their checkpoint.
     */
    public function __construct(public readonly string $fromStep, string $message, ?int $httpStatus = null)
    {
        parent::__construct($message, 'upload_session_lost', $httpStatus);
    }
}
