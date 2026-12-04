<?php

namespace App\Actions\Flows;

use App\Actions\Engine\StartAfterPublish;
use App\Audit\Audit;
use App\Enums\TeamPermission;
use App\Flows\RunStatus;
use App\Jobs\RunFlowJob;
use App\Models\FlowRun;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * "Retry" on a run that failed: the action that failed is tried again, and
 * the ones after it follow. Actions that already succeeded are not run a
 * second time, and what the failed action left behind (a draft it wrote) is
 * picked up again instead of being made twice.
 *
 * The run keeps the actions it started with, also when the flow was edited
 * since. It is the same run, so it is not counted on the flow again, and it
 * keeps its place under the hourly limit.
 *
 * Also what "Try again" on a post's failed first comment, repost or delete
 * later does: those are runs too (StartAfterPublish).
 */
class RetryRun
{
    /**
     * @throws AuthorizationException|ValidationException
     */
    public function handle(User $actor, FlowRun $run): FlowRun
    {
        $flow = $run->flow;
        $team = $flow->team;

        // A run of the composer's "after it is published" belongs to a post, not to a flow
        // anybody made: who may publish may try it again, and its carrier is soft-deleted on purpose.
        $afterPublish = $flow->recipe_key === StartAfterPublish::RECIPE;

        if ($afterPublish && ! $actor->hasTeamPermission($team, TeamPermission::PublishPosts)) {
            throw new AuthorizationException('You are not allowed to publish posts in this workspace.');
        }

        if (! $afterPublish && ! $actor->hasTeamPermission($team, TeamPermission::ManageFlows)) {
            throw new AuthorizationException('You are not allowed to manage flows in this workspace.');
        }

        if ($flow->trashed() && ! $afterPublish) {
            throw ValidationException::withMessages(['run' => 'The flow of this run was deleted.']);
        }

        $run = DB::transaction(function () use ($run) {
            $locked = FlowRun::query()->where('team_id', $run->team_id)->lockForUpdate()->findOrFail($run->id);

            if ($locked->status !== RunStatus::Failed) {
                throw ValidationException::withMessages(['run' => 'Only a run that failed can be retried.']);
            }

            $steps = $locked->steps ?? [];
            $index = $locked->current_step;

            if (isset($steps[$index])) {
                // What it already got done (`output`) stays, so the action picks it up.
                $steps[$index] = [...$steps[$index], 'status' => 'pending', 'attempts' => 0, 'error' => null, 'wait_until' => null, 'finished_at' => null];
            }

            $locked->forceFill([
                'status' => RunStatus::Pending,
                'steps' => $steps,
                'error' => null,
                'finished_at' => null,
                'lease_expires_at' => null,
                'resume_at' => CarbonImmutable::now(),
                'admitted_at' => $locked->admitted_at ?? CarbonImmutable::now(),
                'retries' => $locked->retries + 1,
            ])->save();

            return $locked;
        });

        Audit::record('flow.run_retried', $flow, ['run_id' => $run->id, 'from_action' => $run->current_step + 1], $team, $flow->name, $actor);

        // A hint for a worker; `flows:run` picks the run up if the job is lost.
        RunFlowJob::dispatch($run->id);

        return $run;
    }
}
