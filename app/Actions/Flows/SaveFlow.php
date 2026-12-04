<?php

namespace App\Actions\Flows;

use App\Audit\Audit;
use App\Enums\TeamPermission;
use App\Flows\FlowActor;
use App\Flows\FlowRules;
use App\Flows\FlowStatus;
use App\Flows\InboxAccess;
use App\Models\Flow;
use App\Models\Team;
use App\Models\User;
use App\Webhooks\WebhookSignature;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Create a flow, or save changes to one. A new flow starts switched off;
 * switching on is EnableFlow's job, where the plan limit is checked.
 *
 * Input: `{name, trigger: {type, config}, conditions: [...], actions: [...], recipe_key?, acts_as?}`,
 * checked and tidied by FlowRules. Runs that already started keep the
 * actions they started with.
 *
 * `acts_as` is the member the flow writes posts and answers people as: a
 * member of the workspace who may manage flows. A new flow acts as whoever
 * made it unless told otherwise.
 */
class SaveFlow
{
    public function __construct(private FlowRules $rules, private InboxAccess $inbox) {}

    /**
     * @param  array<string, mixed>  $input
     *
     * @throws AuthorizationException|ValidationException
     */
    public function handle(User $actor, Team $team, array $input, ?Flow $flow = null): Flow
    {
        if (! $actor->hasTeamPermission($team, TeamPermission::ManageFlows) || ($flow !== null && $flow->team_id !== $team->id)) {
            throw new AuthorizationException('You are not allowed to manage flows in this workspace.');
        }

        $data = $this->rules->validate($team, $input);

        return DB::transaction(function () use ($actor, $team, $input, $flow, $data) {
            $created = $flow === null;
            $before = $created ? [] : self::snapshot($flow);

            $flow ??= new Flow([
                'team_id' => $team->id,
                'created_by' => $actor->id,
                'recipe_key' => self::recipeKey($input['recipe_key'] ?? null),
            ]);

            $flow->fill($data);

            if (array_key_exists('acts_as', $input) && $input['acts_as'] !== null) {
                $flow->acts_as = $this->member($team, $input['acts_as']);
            } elseif ($created) {
                $flow->acts_as = $actor->id;
            }
            $flow->signing_secret ??= WebhookSignature::newSecret();

            if (! $created && $flow->isDirty(['trigger_type', 'trigger_config', 'conditions', 'actions'])) {
                $flow->version++;
            }

            // An edit can make a running flow need the Inbox: it cannot stay on without it.
            if ($flow->isActive() && $flow->needsInbox() && ($refusal = $this->inbox->refusal($team)) !== null) {
                $flow->status = FlowStatus::Paused;
                $flow->paused_reason = 'Paused: '.lcfirst($refusal);
            }

            $flow->save();

            if ($created) {
                Audit::record('flow.created', $flow, ['name' => $flow->name, 'trigger' => $flow->trigger_type->value], $team, $flow->name, $actor);
            } elseif (($diff = Audit::diff($before, self::snapshot($flow))) !== []) {
                Audit::record('flow.updated', $flow, ['fields_changed' => $diff['fields_changed'], 'version' => $flow->version], $team, $flow->name, $actor);
            }

            return $flow;
        });
    }

    /**
     * The template a new flow says it was started from. Keys under
     * `system.` are Zenister's own (the carrier of the composer's "after it
     * is published" actions is found by its key, runs while soft-deleted and
     * is retried by whoever may publish): a member's flow never gets one.
     */
    private static function recipeKey(mixed $key): ?string
    {
        if (! is_string($key) || $key === '' || str_starts_with(strtolower(ltrim($key)), 'system.')) {
            return null;
        }

        return substr($key, 0, 60);
    }

    /**
     * The member a flow is asked to act as, when it can.
     *
     * @throws ValidationException
     */
    private function member(Team $team, mixed $id): int
    {
        $id = is_numeric($id) ? (int) $id : 0;

        foreach (FlowActor::eligible($team) as $member) {
            if ($member['id'] === $id) {
                return $id;
            }
        }

        throw ValidationException::withMessages(['acts_as' => 'Pick a member of this workspace who may manage flows.']);
    }

    /**
     * @return array<string, mixed>
     */
    private static function snapshot(Flow $flow): array
    {
        return [
            'name' => $flow->name,
            'acts_as' => $flow->acts_as,
            'trigger' => ['type' => $flow->trigger_type->value, 'config' => $flow->trigger_config],
            'conditions' => $flow->conditions,
            'actions' => $flow->actions,
        ];
    }
}
