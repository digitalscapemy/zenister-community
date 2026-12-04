<?php

namespace App\Http\Controllers\Teams;

use App\Audit\Audit;
use App\Entitlements\Entitlements;
use App\Entitlements\Limit;
use App\Enums\TeamRole;
use App\Http\Controllers\Controller;
use App\Http\Requests\Teams\CreateTeamInvitationRequest;
use App\Http\Requests\Teams\RespondToTeamInvitationRequest;
use App\Jobs\SendTeamInvitation;
use App\Models\Team;
use App\Models\TeamInvitation;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;

class TeamInvitationController extends Controller
{
    /**
     * Store a newly created invitation.
     */
    public function store(CreateTeamInvitationRequest $request, Team $team, Entitlements $entitlements): RedirectResponse
    {
        Gate::authorize('inviteMember', $team);

        // An invitation holds a seat until it is answered or runs out, so a
        // workspace cannot invite its way past the members of its plan.
        $pending = $team->invitations()
            ->whereNull('accepted_at')
            ->where(fn ($query) => $query->whereNull('expires_at')->orWhere('expires_at', '>', now()))
            ->count();

        $entitlements->for($team)->ensure(Limit::Members, $pending + 1);

        $invitation = $team->invitations()->create([
            'email' => $request->validated('email'),
            'role' => TeamRole::from($request->validated('role')),
            'invited_by' => $request->user()->id,
            'expires_at' => now()->addDays(3),
        ]);

        Audit::record('workspace.member.invited', $invitation, [
            'email' => $invitation->email,
            'role' => $invitation->role->value,
        ], team: $team, summary: $invitation->email);

        // The emailed link carries a token of which only the hash is stored.
        SendTeamInvitation::for($invitation);

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Invitation sent.')]);

        return to_route('teams.edit', ['team' => $team->slug]);
    }

    /**
     * Cancel the specified invitation.
     */
    public function destroy(Team $team, TeamInvitation $invitation): RedirectResponse
    {
        abort_unless($invitation->team_id === $team->id, 404);

        Gate::authorize('cancelInvitation', $team);

        $invitation->delete();

        Audit::record('workspace.invitation.cancelled', $invitation, [
            'email' => $invitation->email,
            'role' => $invitation->role->value,
        ], team: $team, summary: $invitation->email);

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Invitation cancelled.')]);

        return to_route('teams.edit', ['team' => $team->slug]);
    }

    /**
     * Accept the invitation.
     */
    public function accept(RespondToTeamInvitationRequest $request, TeamInvitation $invitation, Entitlements $entitlements): RedirectResponse
    {
        $user = $request->user();

        // The plan may have changed since the invitation went out.
        if ($invitation->team->memberships()->where('user_id', $user->id)->doesntExist()) {
            $entitlements->for($invitation->team)->ensure(Limit::Members);
        }

        DB::transaction(function () use ($user, $invitation) {
            $team = $invitation->team;

            $team->memberships()->firstOrCreate(
                ['user_id' => $user->id],
                ['role' => $invitation->role],
            );

            $invitation->update(['accepted_at' => now()]);

            $user->switchTeam($team);

            Audit::record('workspace.member.joined', $user, [
                'email' => $user->email,
                'role' => $invitation->role->value,
                'invited_by' => $invitation->invited_by,
            ], team: $team, summary: $user->email);
        });

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Invitation accepted.')]);

        return to_route('plan');
    }

    /**
     * Decline the invitation.
     */
    public function decline(RespondToTeamInvitationRequest $request, TeamInvitation $invitation): RedirectResponse
    {
        $invitation->delete();

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Invitation declined.')]);

        return to_route('plan');
    }
}
