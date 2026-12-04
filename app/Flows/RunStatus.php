<?php

namespace App\Flows;

/**
 * Where one run of a flow stands. Stored in `flow_runs.status`.
 *
 * `pending` and `waiting` runs are picked up by the dispatcher when their
 * `resume_at` comes; people see both, and `running`, as "Running".
 */
enum RunStatus: string
{
    case Pending = 'pending';
    case Running = 'running';
    case Waiting = 'waiting';
    case Succeeded = 'succeeded';
    case Failed = 'failed';
    case Skipped = 'skipped';

    public function isFinished(): bool
    {
        return in_array($this, [self::Succeeded, self::Failed, self::Skipped], true);
    }

    /**
     * What people see.
     */
    public function publicValue(): string
    {
        return $this->isFinished() ? $this->value : self::Running->value;
    }
}
