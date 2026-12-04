<?php

namespace App\Http\Middleware;

use App\Enums\TeamRole;
use App\Models\Team;
use App\Models\User;
use App\Tenancy\CurrentWorkspace;
use Closure;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Symfony\Component\HttpFoundation\Response;

class EnsureTeamMembership
{
    public const HEADER = 'X-Zenister-Workspace';

    /**
     * Handle an incoming request.
     *
     * @param  Closure(Request): (Response)  $next
     */
    public function handle(Request $request, Closure $next, ?string $minimumRole = null): Response
    {
        [$user, $team] = [$request->user(), $this->team($request)];

        abort_if(! $user || ! $team || ! $user->belongsToTeam($team), 403);

        $this->ensureTeamMemberHasRequiredRole($user, $team, $minimumRole);

        // A page says which workspace it was loaded for (resources/js/lib/workspace.ts).
        // When the current one changed since (another tab, a link), a change sent from
        // that page is refused rather than made in the other workspace.
        if ($request->route('team') === null && ! $request->isMethodSafe() && $this->staleWorkspace($request, $team)) {
            return $request->header('X-Inertia')
                ? Inertia::location(url()->previous())
                : response()->json([
                    'code' => 'workspace_changed',
                    'message' => "You switched to {$team->name} in another tab. Reload this page to carry on.",
                ], Response::HTTP_CONFLICT);
        }

        // The app's pages (/app/...) have no workspace in the path: they work in
        // the person's current one. A link that names one (`?workspace=slug`,
        // from an email or a notification) makes it the current one first.
        if ($request->route('team') === null && ! $user->isCurrentTeam($team)) {
            $user->switchTeam($team);
        }

        // From here on, queries on workspace-owned models only see this workspace
        // (App\Tenancy\WorkspaceScope), whatever the controller asks for.
        return CurrentWorkspace::run($team->id, fn () => $next($request));
    }

    /**
     * Whether the request came from a page of another workspace than the one
     * it would act in. Requests that do not say (other clients, tests) pass.
     */
    protected function staleWorkspace(Request $request, Team $team): bool
    {
        $sent = $request->header(self::HEADER);

        return is_string($sent) && $sent !== '' && $request->query('workspace') === null && ! hash_equals($team->slug, $sent);
    }

    /**
     * Ensure the given user has at least the given role, if applicable.
     */
    protected function ensureTeamMemberHasRequiredRole(User $user, Team $team, ?string $minimumRole): void
    {
        if ($minimumRole === null) {
            return;
        }

        $role = $user->teamRole($team);

        $requiredRole = TeamRole::tryFrom($minimumRole);

        abort_if(
            $requiredRole === null ||
            $role === null ||
            ! $role->isAtLeast($requiredRole),
            403,
        );
    }

    /**
     * Get the team associated with the request.
     */
    protected function team(Request $request): ?Team
    {
        $team = $request->route('team');

        if ($team === null && is_string($slug = $request->query('workspace')) && $slug !== '') {
            $team = $slug;
        }

        if (is_string($team)) {
            return Team::where('slug', $team)->first();
        }

        if ($team instanceof Team) {
            return $team;
        }

        // No workspace named: the current one, or the personal one when the
        // current one is gone or the person was removed from it.
        $user = $request->user();
        $current = $user?->currentTeam;

        return $current !== null && $user->belongsToTeam($current) ? $current : $user?->personalTeam();
    }
}
