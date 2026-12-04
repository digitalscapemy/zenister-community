<?php

namespace App\Http\Controllers\Teams;

use App\Audit\Audit;
use App\Enums\TeamRole;
use App\Http\Controllers\Controller;
use App\Http\Requests\Teams\UpdateTeamMemberRequest;
use App\Models\Team;
use App\Models\User;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;

class TeamMemberController extends Controller
{
    /**
     * Update the specified team member's role.
     */
    public function update(UpdateTeamMemberRequest $request, Team $team, User $user): RedirectResponse
    {
        Gate::authorize('updateMember', $team);

        $newRole = TeamRole::from($request->validated('role'));

        $membership = $team->memberships()
            ->where('user_id', $user->id)
            ->firstOrFail();

        // The owner's role only changes through an ownership transfer.
        abort_if($membership->role === TeamRole::Owner, 403, __('The role of the workspace owner cannot be changed.'));

        $oldRole = $membership->role;

        DB::transaction(function () use ($membership, $newRole, $oldRole, $team, $user) {
            $membership->update(['role' => $newRole]);

            if ($oldRole !== $newRole) {
                Audit::record('workspace.member.role_changed', $user, [
                    'email' => $user->email,
                    'from' => $oldRole->value,
                    'to' => $newRole->value,
                ], team: $team, summary: $user->email);
            }
        });

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Member role updated.')]);

        return to_route('teams.edit', ['team' => $team->slug]);
    }

    /**
     * Remove the specified team member.
     */
    public function destroy(Team $team, User $user): RedirectResponse
    {
        Gate::authorize('removeMember', $team);

        abort_if($team->owner()?->is($user), 403, __('The workspace owner cannot be removed.'));

        DB::transaction(function () use ($team, $user) {
            $role = $user->teamRole($team);

            $removed = $team->memberships()
                ->where('user_id', $user->id)
                ->delete();

            if ($removed > 0) {
                Audit::record('workspace.member.removed', $user, ['email' => $user->email, 'role' => $role?->value], team: $team, summary: $user->email);
            }
        });

        if ($user->isCurrentTeam($team)) {
            $user->switchTeam($user->personalTeam());
        }

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Member removed.')]);

        return to_route('teams.edit', ['team' => $team->slug]);
    }
}
