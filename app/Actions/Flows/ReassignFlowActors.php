<?php

namespace App\Actions\Flows;

use App\Audit\Audit;
use App\Flows\FlowActor;
use App\Models\Flow;
use App\Models\Team;
use App\Notifications\Flows\FlowsReassignedNotification;
use Illuminate\Support\Facades\DB;

/**
 * Hand the flows of a member who left the workspace, or who may no longer
 * manage flows, to the workspace's owner, and write it down (`flow.reassigned`
 * in the audit log), so the Flows page always says who a flow really acts as.
 *
 * Runs with `flows:run`. A flow never stops for this: until it is handed
 * over it already runs as the owner (FlowActor).
 */
class ReassignFlowActors
{
    /**
     * @param  Team|null  $team  Only this workspace; null = every workspace.
     * @return int How many flows were handed over.
     */
    public function handle(?Team $team = null): int
    {
        // Who each workspace's flows act as, one row per member.
        $pairs = Flow::query()
            ->when($team !== null, fn ($query) => $query->where('team_id', $team?->id))
            ->toBase()
            ->selectRaw('team_id, coalesce(acts_as, created_by) as actor')
            ->distinct()
            ->get();

        $handed = 0;

        foreach ($pairs->groupBy('team_id') as $teamId => $rows) {
            $workspace = $team !== null && $team->id === (int) $teamId ? $team : Team::query()->find($teamId);

            if ($workspace === null) {
                continue;
            }

            $eligible = FlowActor::eligible($workspace);
            $ids = array_column($eligible, 'id');
            $owner = collect($eligible)->firstWhere('role', 'owner');

            // A workspace without an owner has nobody to hand a flow to.
            if ($owner === null) {
                continue;
            }

            foreach ($rows as $row) {
                $actor = $row->actor === null ? null : (int) $row->actor;

                if ($actor !== null && in_array($actor, $ids, true)) {
                    continue;
                }

                $handed += $this->handOver($workspace, $actor, $owner['id']);
            }
        }

        return $handed;
    }

    private function handOver(Team $team, ?int $from, int $to): int
    {
        return DB::transaction(function () use ($team, $from, $to) {
            $flows = Flow::query()
                ->where('team_id', $team->id)
                ->when(
                    $from === null,
                    fn ($query) => $query->whereNull('acts_as')->whereNull('created_by'),
                    fn ($query) => $query->where(fn ($who) => $who
                        ->where('acts_as', $from)
                        ->orWhere(fn ($made) => $made->whereNull('acts_as')->where('created_by', $from))),
                )
                ->lockForUpdate()
                ->get();

            foreach ($flows as $flow) {
                $flow->forceFill(['acts_as' => $to])->save();

                Audit::system('flow.reassigned', $flow, [
                    'from_user_id' => $from,
                    'to_user_id' => $to,
                    'reason' => 'member_left_or_lost_access',
                ], $team, $flow->name);
            }

            FlowsReassignedNotification::announce($team, $flows, $from, $to);

            return $flows->count();
        });
    }
}
