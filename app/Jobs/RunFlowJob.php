<?php

namespace App\Jobs;

use App\Flows\FlowRunner;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * Carry one run of a flow forward. All the rules live in FlowRunner.
 *
 * The queue is only a hint that a run is due. The truth is the run's row
 * (`resume_at`): a job that is lost is made up for by `flows:run`, and a
 * job that arrives twice or early does nothing. So the job is never
 * retried by the queue itself.
 */
class RunFlowJob implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    // Below the queue's retry_after (90 s), so a run still going is never handed out twice.
    public int $timeout = 80;

    public function __construct(public string $runId) {}

    public function handle(FlowRunner $runner): void
    {
        $runner->run($this->runId);
    }
}
