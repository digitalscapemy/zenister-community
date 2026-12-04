<?php

namespace App\Flows;

use App\Enums\TeamPermission;
use App\Models\Flow;
use App\Models\Team;
use App\Models\User;

/**
 * Who a flow acts as when it writes posts and answers people.
 *
 * A flow acts as the member it was given (`flows.acts_as`), else as the
 * member who made it. That only holds while that member is in the
 * workspace and may manage flows; once they left or lost the right, the
 * flow acts as the workspace's owner, and ReassignFlowActors writes that
 * down so the Flows page says who it is.
 */
final class FlowActor
{
    /**
     * The member the flow acts as right now, or null when nobody in the
     * workspace may run it.
     */
    public static function for(Flow $flow): ?User
    {
        $candidates = [
            $flow->acts_as === null ? null : $flow->actsAs,
            $flow->creator,
            $flow->team->owner(),
        ];

        foreach ($candidates as $candidate) {
            if ($candidate instanceof User && $candidate->hasTeamPermission($flow->team, TeamPermission::ManageFlows)) {
                return $candidate;
            }
        }

        return null;
    }

    /**
     * The members a flow of this workspace can act as: everyone who may
     * manage flows, by name.
     *
     * @return list<array{id: int, name: string, role: string}>
     */
    public static function eligible(Team $team): array
    {
        $members = [];

        foreach ($team->memberships()->with('user')->get() as $membership) {
            if ($membership->role->hasPermission(TeamPermission::ManageFlows)) {
                $members[] = ['id' => $membership->user_id, 'name' => $membership->user->name, 'role' => $membership->role->value];
            }
        }

        usort($members, fn (array $a, array $b) => strcasecmp($a['name'], $b['name']));

        return $members;
    }

    /**
     * What the Flows page shows: who the flow acts as, and whether that is
     * the member it was given or the owner standing in.
     *
     * @param  list<array{id: int, name: string, role: string}>  $eligible  From `eligible()`, so a list of flows asks once.
     * @return array{id: int, name: string, stand_in: bool}|null
     */
    public static function present(Flow $flow, array $eligible): ?array
    {
        $byId = array_column($eligible, null, 'id');
        $wanted = $flow->acts_as ?? $flow->created_by;

        if ($wanted !== null && isset($byId[$wanted])) {
            return ['id' => $wanted, 'name' => $byId[$wanted]['name'], 'stand_in' => false];
        }

        // The creator, when another member was picked and has left since.
        if ($flow->created_by !== null && isset($byId[$flow->created_by])) {
            return ['id' => $flow->created_by, 'name' => $byId[$flow->created_by]['name'], 'stand_in' => true];
        }

        foreach ($eligible as $member) {
            if ($member['role'] === 'owner') {
                return ['id' => $member['id'], 'name' => $member['name'], 'stand_in' => true];
            }
        }

        return null;
    }
}
