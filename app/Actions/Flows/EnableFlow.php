<?php

namespace App\Actions\Flows;

use App\Audit\Audit;
use App\Entitlements\Entitlements;
use App\Entitlements\Limit;
use App\Enums\TeamPermission;
use App\Exceptions\PlanLimitReached;
use App\Flows\FlowStatus;
use App\Flows\InboxAccess;
use App\Models\Flow;
use App\Models\Source;
use App\Models\Team;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Switch a flow on. Refused when the plan's number of active flows is used
 * up, when the flow needs the Inbox and the Inbox is not there or not part
 * of the workspace's plan (InboxAccess), or when its feed is gone. Switching on a flow Zenister paused resets its fuse.
 */
class EnableFlow
{
    public function __construct(private Entitlements $entitlements, private InboxAccess $inbox) {}

    /**
     * @throws AuthorizationException|ValidationException|PlanLimitReached
     */
    public function handle(User $actor, Flow $flow): Flow
    {
        $team = $flow->team;

        if (! $actor->hasTeamPermission($team, TeamPermission::ManageFlows)) {
            throw new AuthorizationException('You are not allowed to manage flows in this workspace.');
        }

        if ($flow->needsInbox() && ($refusal = $this->inbox->refusal($team)) !== null) {
            throw ValidationException::withMessages(['flow' => "{$refusal} The flow is saved and stays off until then."]);
        }

        $source = $flow->trigger_config['source_id'] ?? null;

        if (is_string($source) && ! Source::query()->where('team_id', $team->id)->whereKey($source)->exists()) {
            throw ValidationException::withMessages(['flow' => 'The feed of this flow was removed. Choose another feed first.']);
        }

        return DB::transaction(function () use ($actor, $flow, $team) {
            // One at a time per workspace, so two flows cannot both take the last place.
            Team::query()->whereKey($team->id)->lockForUpdate()->first();

            $flow = Flow::query()->where('team_id', $team->id)->lockForUpdate()->findOrFail($flow->id);

            if ($flow->isActive()) {
                return $flow;
            }

            $this->entitlements->forget($team);
            $this->entitlements->for($team)->ensure(Limit::ActiveFlows);

            $was = $flow->status;

            $flow->forceFill([
                'status' => FlowStatus::Active,
                'consecutive_failures' => 0,
                'paused_reason' => null,
            ])->save();

            $this->entitlements->forget($team);

            Audit::record('flow.enabled', $flow, ['was' => $was->value], $team, $flow->name, $actor);

            return $flow;
        });
    }
}
