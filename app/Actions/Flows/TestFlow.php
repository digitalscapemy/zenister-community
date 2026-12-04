<?php

namespace App\Actions\Flows;

use App\Audit\Audit;
use App\Enums\TeamPermission;
use App\Flows\FlowEngine;
use App\Flows\TestTriggers;
use App\Models\Flow;
use App\Models\FlowRun;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Validation\ValidationException;

/**
 * "Test run": run a flow once, now, whether it is switched on or not, with
 * what set it off the last time (or the newest real thing its trigger is
 * about, or a sample: see TestTriggers).
 *
 * By default nothing is sent anywhere: every action only says what it
 * would do. With `$real`, which the member has to confirm on the page, the
 * actions are carried out for real, so a reply is sent and a post is made.
 * A real run needs something real to act on, so it is refused when only a
 * sample is there. Either way the run is marked as a test and is never
 * counted on the flow.
 */
class TestFlow
{
    public function __construct(private FlowEngine $engine) {}

    /**
     * @throws AuthorizationException|ValidationException
     */
    public function handle(User $actor, Flow $flow, bool $real = false): FlowRun
    {
        $team = $flow->team;

        if (! $actor->hasTeamPermission($team, TeamPermission::ManageFlows)) {
            throw new AuthorizationException('You are not allowed to manage flows in this workspace.');
        }

        if ($flow->actions === []) {
            throw ValidationException::withMessages(['flow' => 'This flow has no action yet. Add one and save it first.']);
        }

        [$context, $from] = TestTriggers::for($flow);

        if ($real && $from === TestTriggers::SAMPLE) {
            throw ValidationException::withMessages([
                'flow' => 'There is nothing real to run this flow on yet: it has never been set off. A test that sends nothing still works.',
            ]);
        }

        $run = $this->engine->test($flow, $context, $from, ! $real);

        if ($real) {
            Audit::record('flow.tested', $flow, ['run_id' => $run->id, 'with' => $from], $team, $flow->name, $actor);
        }

        return $run;
    }
}
