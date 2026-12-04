<?php

namespace App\Api\Members;

use App\Api\Problems\Problem;
use App\Api\PublicId;
use App\Audit\Audit;
use App\Entitlements\Entitlements;
use App\Entitlements\Limit;
use App\Enums\TeamRole;
use App\Exceptions\EntitlementException;
use App\Jobs\SendTeamInvitation;
use App\Models\Membership;
use App\Models\Team;
use App\Models\TeamInvitation;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\Response;

/**
 * Inviting and managing members for the public API (docs/API.md section
 * 4.2), with the rules of the Workspaces screen. Those rules live in the
 * app's controllers and form requests (App\Http\Controllers\Teams,
 * App\Http\Requests\Teams), not in an action, so they are repeated here
 * one for one:
 *
 *   - nobody is invited as, or made, an owner;
 *   - nobody hands out a role above their own;
 *   - a pending invitation holds a seat of the plan's members;
 *   - the owner's role does not change and the owner is not removed.
 *
 * Whether the acting member may invite, cancel, update or remove at all is
 * the route's permission (routes/api.php).
 */
final class MemberAdmin
{
    public function __construct(private Entitlements $entitlements) {}

    /**
     * Invitations that still hold a seat: not answered and not run out.
     *
     * @param  Builder<TeamInvitation>  $query
     * @return Builder<TeamInvitation>
     */
    public static function pending(Builder $query): Builder
    {
        return $query
            ->whereNull('accepted_at')
            ->where(fn (Builder $query) => $query->whereNull('expires_at')->orWhere('expires_at', '>', now()));
    }

    /**
     * Send an invitation by email.
     *
     * @throws Problem already_exists, role_forbidden
     * @throws EntitlementException when the plan's members are used up
     */
    public function invite(Team $team, User $by, string $email, TeamRole $role): TeamInvitation
    {
        $this->ensureCanGrant($team, $by, $role);

        $lower = mb_strtolower($email);

        $member = $team->members()->whereRaw('LOWER(email) = ?', [$lower])->first();

        if ($member !== null) {
            throw new Problem('already_exists', Response::HTTP_CONFLICT, 'This person is already a member of the workspace.', [
                'existing_id' => PublicId::encode(PublicId::MEMBER, $member->id),
            ]);
        }

        $waiting = self::pending(TeamInvitation::query()->where('team_id', $team->id))
            ->whereRaw('LOWER(email) = ?', [$lower])
            ->first();

        if ($waiting !== null) {
            throw new Problem('already_exists', Response::HTTP_CONFLICT, 'An invitation has already been sent to this email address.', [
                'existing_id' => PublicId::encode(PublicId::INVITE, $waiting->id),
            ]);
        }

        // An invitation holds a seat until it is answered or runs out, so a
        // workspace cannot invite its way past the members of its plan.
        $pending = self::pending(TeamInvitation::query()->where('team_id', $team->id))->count();

        $this->entitlements->for($team)->ensure(Limit::Members, $pending + 1);

        $invitation = $team->invitations()->create([
            'email' => $email,
            'role' => $role,
            'invited_by' => $by->id,
            'expires_at' => now()->addDays(3),
        ]);

        Audit::record('workspace.member.invited', $invitation, [
            'email' => $invitation->email,
            'role' => $invitation->role->value,
        ], team: $team, summary: $invitation->email, actor: $by);

        // The emailed link carries a token of which only the hash is stored.
        SendTeamInvitation::for($invitation);

        return $invitation;
    }

    /**
     * Take an invitation back before it is answered.
     *
     * @throws Problem invalid_state when it was accepted already
     */
    public function cancel(Team $team, User $by, TeamInvitation $invitation): void
    {
        if ($invitation->isAccepted()) {
            throw Problem::invalidState('This invitation was accepted. Remove the member instead.', 'accepted', ['pending', 'expired']);
        }

        $invitation->delete();

        Audit::record('workspace.invitation.cancelled', $invitation, [
            'email' => $invitation->email,
            'role' => $invitation->role->value,
        ], team: $team, summary: $invitation->email, actor: $by);
    }

    /**
     * Give a member another role.
     *
     * @throws Problem role_forbidden
     */
    public function changeRole(Team $team, User $by, Membership $membership, TeamRole $role): Membership
    {
        // The owner's role only changes through an ownership transfer, in the app.
        if ($membership->role === TeamRole::Owner) {
            throw Problem::roleForbidden(detail: 'The role of the workspace owner cannot be changed.');
        }

        $this->ensureCanGrant($team, $by, $role);

        $old = $membership->role;

        if ($old === $role) {
            return $membership;
        }

        DB::transaction(function () use ($membership, $role, $old, $team, $by) {
            $membership->update(['role' => $role]);

            $user = $membership->user;

            Audit::record('workspace.member.role_changed', $user, [
                'email' => $user->email,
                'from' => $old->value,
                'to' => $role->value,
            ], team: $team, summary: $user->email, actor: $by);
        });

        $this->entitlements->forget($team);

        return $membership;
    }

    /**
     * Take a member out of the workspace. Their API keys and connected
     * apps stop working at once: both act with the member's role.
     *
     * @throws Problem role_forbidden
     */
    public function remove(Team $team, User $by, Membership $membership): void
    {
        if ($membership->role === TeamRole::Owner) {
            throw Problem::roleForbidden(detail: 'The workspace owner cannot be removed.');
        }

        $user = $membership->user;
        $role = $membership->role;

        DB::transaction(function () use ($team, $by, $user, $role) {
            $removed = $team->memberships()->where('user_id', $user->id)->delete();

            if ($removed > 0) {
                Audit::record('workspace.member.removed', $user, ['email' => $user->email, 'role' => $role->value], team: $team, summary: $user->email, actor: $by);
            }
        });

        if ($user->isCurrentTeam($team)) {
            $personal = $user->personalTeam();

            if ($personal !== null) {
                $user->switchTeam($personal);
            }
        }

        $this->entitlements->forget($team);
    }

    /**
     * Owner is never handed out, and nobody hands out a role above their own.
     *
     * @throws Problem
     */
    private function ensureCanGrant(Team $team, User $by, TeamRole $role): void
    {
        if ($role === TeamRole::Owner) {
            throw Problem::invalid('role', 'invalid_value', 'Nobody can be made an owner here. Ownership is transferred in the app.');
        }

        $own = $by->teamRole($team);

        if ($own === null || ! $own->isAtLeast($role)) {
            throw Problem::roleForbidden(detail: 'The member who created this key cannot give someone a role higher than their own.');
        }
    }
}
