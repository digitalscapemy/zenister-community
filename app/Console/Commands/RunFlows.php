<?php

namespace App\Console\Commands;

use App\Actions\Flows\ReassignFlowActors;
use App\Flows\RunStatus;
use App\Jobs\RunFlowJob;
use App\Models\FlowRun;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('flows:run')]
#[Description('Queue the flow runs that are due (delayed actions, lost jobs, runs that waited for a place), hand over the flows of members who left, and delete old run history')]
class RunFlows extends Command
{
    /** Finished runs are kept this long (docs/DATA-MODEL.md section 5). */
    public const KEEP_DAYS = 90;

    /**
     * Runs every minute (routes/console.php). It is the clock of every
     * delayed action ("post again after 24 hours", "delete on a date"):
     * the run's row says when, this finds it when the time has come. Also
     * the safety net under the queue: a run whose job was lost, or whose
     * worker died, is queued again from its row. Safe to run at the same
     * moment as the jobs themselves: every run is claimed exactly once.
     *
     * It also finds the runs that waited for a place under the hourly
     * limit (their `resume_at` is when one frees up), and gives the flows
     * of a member who left the workspace to its owner.
     */
    public function handle(ReassignFlowActors $reassign): int
    {
        $queued = 0;

        FlowRun::query()
            ->where(fn ($query) => $query
                ->where(fn ($waiting) => $waiting
                    ->where('status', RunStatus::Waiting->value)
                    ->where('resume_at', '<=', now()))
                // A minute of grace: the job that was queued for a new run gets to go first.
                ->orWhere(fn ($pending) => $pending
                    ->where('status', RunStatus::Pending->value)
                    ->where('resume_at', '<=', now()->subMinute()))
                ->orWhere(fn ($lost) => $lost
                    ->where('status', RunStatus::Running->value)
                    ->where('lease_expires_at', '<', now())))
            ->orderBy('resume_at')
            // Runs that wait for a place share a time: they go in the order they were written.
            ->orderBy('created_at')
            ->orderBy('id')
            ->limit((int) config('flows.dispatch_batch'))
            ->pluck('id')
            ->each(function (string $id) use (&$queued) {
                RunFlowJob::dispatch($id);
                $queued++;
            });

        $deleted = FlowRun::query()
            ->whereIn('status', [RunStatus::Succeeded->value, RunStatus::Failed->value, RunStatus::Skipped->value])
            ->where('finished_at', '<', now()->subDays(self::KEEP_DAYS))
            ->limit(5000)
            ->delete();

        // Never in the way of the runs: a flow without its member still runs as the owner meanwhile.
        $handed = (int) rescue(fn () => $reassign->handle(), 0);

        $this->info("Queued {$queued} run(s), handed over {$handed} flow(s), deleted {$deleted} old run(s).");

        return self::SUCCESS;
    }
}
