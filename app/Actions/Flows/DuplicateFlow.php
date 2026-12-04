<?php

namespace App\Actions\Flows;

use App\Audit\Audit;
use App\Enums\TeamPermission;
use App\Models\Flow;
use App\Models\User;
use App\Webhooks\WebhookSignature;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Str;

/**
 * A copy of a flow, switched off, with a signing secret of its own and no
 * history.
 */
class DuplicateFlow
{
    /**
     * @throws AuthorizationException
     */
    public function handle(User $actor, Flow $flow): Flow
    {
        if (! $actor->hasTeamPermission($flow->team, TeamPermission::ManageFlows)) {
            throw new AuthorizationException('You are not allowed to manage flows in this workspace.');
        }

        $copy = new Flow([
            'team_id' => $flow->team_id,
            'name' => Str::limit("Copy of {$flow->name}", 120, ''),
            'recipe_key' => $flow->recipe_key,
            'trigger_type' => $flow->trigger_type,
            'trigger_config' => $flow->trigger_config,
            'conditions' => $flow->conditions,
            'actions' => $flow->actions,
            'created_by' => $actor->id,
        ]);
        $copy->signing_secret = WebhookSignature::newSecret();
        $copy->save();

        Audit::record('flow.created', $copy, ['name' => $copy->name, 'copy_of' => $flow->id], $flow->team, $copy->name, $actor);

        return $copy;
    }
}
