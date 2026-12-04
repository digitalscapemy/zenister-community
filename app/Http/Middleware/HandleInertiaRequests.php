<?php

namespace App\Http\Middleware;

use App\Entitlements\Entitlements;
use App\Enums\SocialProvider;
use App\Inbox\InboxBadge;
use App\Notifications\NotificationCentre;
use App\Tenancy\CurrentWorkspace;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Middleware;

class HandleInertiaRequests extends Middleware
{
    /**
     * The root template that's loaded on the first page visit.
     *
     * @see https://inertiajs.com/server-side-setup#root-template
     *
     * @var string
     */
    protected $rootView = 'app';

    /**
     * Determines the current asset version.
     *
     * @see https://inertiajs.com/asset-versioning
     */
    public function version(Request $request): ?string
    {
        return parent::version($request);
    }

    /**
     * Define the props that are shared by default.
     *
     * @see https://inertiajs.com/shared-data
     *
     * @return array<string, mixed>
     */
    public function share(Request $request): array
    {
        $user = $request->user();

        return [
            ...parent::share($request),
            'name' => config('app.name'),
            'auth' => [
                'user' => $user,
                // "Create workspace" only shows once a workspace they own is on a paid plan.
                'canCreateWorkspaces' => $user?->canCreateWorkspaces() ?? false,
            ],
            // Sign-in providers that are switched on, for the "Continue with Google" buttons.
            // Product analytics (/admin, Integrations, PostHog), or null when switched off.
            // The project key is public by design: it can only send events.
            'analytics' => fn () => self::analytics(),
            'socialProviders' => fn () => array_map(
                fn (SocialProvider $provider) => ['key' => $provider->value, 'name' => $provider->label()],
                SocialProvider::available(),
            ),
            'currentTeam' => fn () => $user?->currentTeam ? $user->toUserTeam($user->currentTeam) : null,
            'teams' => fn () => $user?->toUserTeams(includeCurrent: true) ?? [],
            // What the user may do in the current workspace, as TeamPermission values. Read it with `useCan()`.
            'permissions' => fn () => $user?->currentTeam ? $user->teamPermissionValues($user->currentTeam) : [],
            // Open conversations with something unread, for the badge on the navigation rail. Null = no badge (no inbox in the plan, or not for this role).
            'inboxUnread' => fn () => CurrentWorkspace::run($user?->current_team_id, fn () => app(InboxBadge::class)->for($user)),
            // Unread notifications of the signed-in person, for the bell on the navigation rail.
            'notificationsUnread' => fn () => app(NotificationCentre::class)->unreadCount($user),
            // Only resolved when a page asks for it by name (partial reload).
            'entitlements' => Inertia::optional(
                // The current workspace, which on a settings page is not always the one in the address.
                fn () => $user?->currentTeam
                    ? CurrentWorkspace::run($user->current_team_id, fn () => app(Entitlements::class)->for($user->currentTeam)->summary())
                    : null,
            ),
        ];
    }

    /**
     * @return array{posthog: array{key: string, host: string}}|null
     */
    private static function analytics(): ?array
    {
        $key = config('services.posthog.project_key');

        if (! (bool) config('services.posthog.enabled') || ! is_string($key) || $key === '') {
            return null;
        }

        return ['posthog' => ['key' => $key, 'host' => rtrim((string) config('services.posthog.host', 'https://us.i.posthog.com'), '/')]];
    }
}
