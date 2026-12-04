<?php

namespace App\Actions\Flows;

use App\Audit\Audit;
use App\Entitlements\Entitlements;
use App\Enums\TeamPermission;
use App\Flows\FlowStatus;
use App\Models\Flow;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;

/**
 * Switch a flow off. Nothing new starts; runs that are already under way,
 * the ones waiting for a delayed action included, are left to finish.
 */
class DisableFlow
{
    public function __construct(private Entitlements $entitlements) {}

    /**
     * @throws AuthorizationException
     */
    public function handle(User $actor, Flow $flow): Flow
    {
        if (! $actor->hasTeamPermission($flow->team, TeamPermission::ManageFlows)) {
            throw new AuthorizationException('You are not allowed to manage flows in this workspace.');
        }

        if ($flow->status === FlowStatus::Paused) {
            return $flow;
        }

        $was = $flow->status;

        $flow->forceFill(['status' => FlowStatus::Paused, 'paused_reason' => null])->save();

        $this->entitlements->forget($flow->team);

        Audit::record('flow.disabled', $flow, ['was' => $was->value], $flow->team, $flow->name, $actor);

        return $flow;
    }
}
