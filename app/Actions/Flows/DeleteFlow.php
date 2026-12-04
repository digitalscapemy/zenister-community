<?php

namespace App\Actions\Flows;

use App\Audit\Audit;
use App\Entitlements\Entitlements;
use App\Enums\TeamPermission;
use App\Models\Flow;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;

/**
 * Delete a flow. Its run history is kept for a while; runs that were
 * waiting for a delayed action are cancelled when their time comes.
 */
class DeleteFlow
{
    public function __construct(private Entitlements $entitlements) {}

    /**
     * @throws AuthorizationException
     */
    public function handle(User $actor, Flow $flow): void
    {
        if (! $actor->hasTeamPermission($flow->team, TeamPermission::ManageFlows)) {
            throw new AuthorizationException('You are not allowed to manage flows in this workspace.');
        }

        $flow->delete();

        $this->entitlements->forget($flow->team);

        Audit::record('flow.deleted', $flow, ['name' => $flow->name, 'status' => $flow->status->value, 'runs' => $flow->run_count], $flow->team, $flow->name, $actor);
    }
}
