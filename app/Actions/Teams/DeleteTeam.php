<?php

namespace App\Actions\Teams;

use App\Audit\Audit;
use App\Enums\ChannelStatus;
use App\Jobs\PurgeWorkspace;
use App\Models\ApiKey;
use App\Models\Team;
use App\Models\User;
use Illuminate\Support\Facades\DB;

/**
 * Delete a workspace.
 *
 * In the request: nobody can reach it any more. Members and invitations are
 * removed, its API keys are revoked and the workspace is soft-deleted, which
 * is what every door checks (the URL binding, the API key and the MCP token
 * all look the workspace up without deleted ones).
 *
 * In a queued job (PurgeWorkspace): everything the workspace held is really
 * removed: platform tokens are revoked, files leave storage, rows are deleted.
 * Invoices and payments are kept for accounting, detached from the workspace.
 */
class DeleteTeam
{
    /**
     * @param  User|null  $by  Who deleted it; their own current workspace is left for the caller to change.
     */
    public function handle(Team $team, ?User $by = null): void
    {
        DB::transaction(function () use ($team, $by) {
            User::query()
                ->where('current_team_id', $team->id)
                ->when($by !== null, fn ($query) => $query->where('id', '!=', $by?->id))
                ->each(function (User $member) use ($team) {
                    $next = $member->personalTeam();
                    $next = $next !== null && $next->id !== $team->id ? $next : $member->fallbackTeam($team);

                    if ($next === null || ! $member->switchTeam($next)) {
                        $member->forceFill(['current_team_id' => null])->save();
                    }
                });

            $members = $team->memberships()->count();

            $team->invitations()->delete();
            $team->memberships()->delete();

            ApiKey::query()
                ->where('team_id', $team->id)
                ->whereNull('revoked_at')
                ->update(['revoked_at' => now(), 'revoked_by' => $by?->id]);

            // Nothing more is published, pulled or refreshed for its channels from this moment
            // (the engine and the syncs skip disconnected channels). The tokens are revoked
            // and deleted by the purge. Straight to the table: no observers, no webhooks.
            DB::table('channels')
                ->where('team_id', $team->id)
                ->whereNull('disconnected_at')
                ->update(['status' => ChannelStatus::Disconnected->value, 'disconnected_at' => now()]);

            $team->delete();

            Audit::record('workspace.deleted', $team, ['name' => $team->name, 'members' => $members], team: $team, summary: $team->name, actor: $by);
        });

        PurgeWorkspace::dispatch($team->id)->afterCommit();
    }
}
