<?php

namespace App\Mcp\OAuth;

use App\Entitlements\Entitlements;
use App\Entitlements\Feature;
use App\Enums\TeamPermission;
use App\Mcp\Admin\AdminMcpAccess;
use App\Models\Team;
use App\Models\User;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;
use Laravel\Passport\Client;

/**
 * The consent screen an MCP client sends people to: which app is asking,
 * which workspace it may act in, and what it may do there.
 */
class ConsentScreen
{
    /** Session: the pending authorization (by its auth token) is for the admin server. */
    public const ADMIN_SESSION = 'mcp.oauth.admin_consent';

    public function __construct(private Entitlements $entitlements) {}

    /**
     * @param  array<string, mixed>  $parameters  What Passport hands its authorization view.
     */
    public function render(array $parameters): Response
    {
        /** @var Client $client */
        $client = $parameters['client'];
        /** @var User $user */
        $user = $parameters['user'];
        /** @var Request $request */
        $request = $parameters['request'];

        $requested = array_values(array_map(fn ($scope) => (string) $scope->id, $parameters['scopes'] ?? []));
        $redirect = $request->query('redirect_uri');
        $redirect = is_string($redirect) && $redirect !== '' ? $redirect : ($client->redirect_uris[0] ?? '');

        if (self::isAdminRequest($requested, $request->query('resource'))) {
            return $this->renderAdmin($client, $user, $request, (string) $parameters['authToken'], $redirect);
        }

        $workspaces = $user->teams()->orderBy('teams.name')->get()->map(function (Team $team) use ($user): array {
            $role = $user->teamRole($team);

            return [
                'id' => $team->id,
                'name' => $team->name,
                'role' => $role?->value,
                'roleLabel' => $role?->label(),
                'isCurrent' => $user->isCurrentTeam($team),
                // Null = can be picked; otherwise why not.
                'refusal' => $this->refusalFor($user, $team),
            ];
        })->values()->all();

        $scopes = [];

        foreach ($this->offered($requested) as $id) {
            $scopes[] = ['id' => $id, ...Scopes::grantable()[$id]];
        }

        return Inertia::render('oauth/authorize', [
            'mode' => 'workspace',
            'app' => [
                'name' => $client->name,
                // Where the person is sent next: an app's name is whatever the app says it is.
                'returnsTo' => self::host($redirect),
            ],
            'workspaces' => $workspaces,
            'scopes' => $scopes,
            'authToken' => $parameters['authToken'],
            'csrfToken' => csrf_token(),
            'action' => route('passport.authorizations.approve'),
        ]);
    }

    /**
     * Whether an authorization request is for the superadmin server: it asks
     * for `admin:use`, or names `/mcp/admin` as the resource (RFC 8707). Such
     * a request only ever gets the admin flow, whatever else it asks for.
     *
     * @param  list<string>  $requested
     */
    public static function isAdminRequest(array $requested, mixed $resource = null): bool
    {
        if (in_array(Scopes::ADMIN, $requested, true)) {
            return true;
        }

        return is_string($resource) && $resource !== '' && rtrim($resource, '/') === rtrim(route('mcp.admin'), '/');
    }

    /**
     * The admin variant: no workspace and no scopes to pick, a warning, and
     * no Allow button for someone who is not allowed into /admin.
     */
    private function renderAdmin(Client $client, User $user, Request $request, string $authToken, string $redirect): Response
    {
        // ApproveAuthorizationController only takes the admin answer for this pending request.
        $request->session()->put(self::ADMIN_SESSION, $authToken);

        return Inertia::render('oauth/authorize', [
            'mode' => 'admin',
            'app' => [
                'name' => $client->name,
                'returnsTo' => self::host($redirect),
            ],
            'admin' => [
                'allowed' => AdminMcpAccess::atConsent($user),
                'refusal' => AdminMcpAccess::atConsent($user)
                    ? null
                    : 'Only a Zenister superadmin with two-factor authentication on can connect an app to the admin server.',
                'email' => $user->email,
            ],
            'workspaces' => [],
            'scopes' => [],
            'authToken' => $authToken,
            'csrfToken' => csrf_token(),
            'action' => route('passport.authorizations.approve'),
        ]);
    }

    /**
     * The scopes put in front of the person: the grantable ones the client
     * asked for, or all of them when it asked for none by name (a client
     * that only knows `mcp:use`).
     *
     * @param  list<string>  $requested
     * @return list<string>
     */
    public function offered(array $requested): array
    {
        $asked = Scopes::onlyGrantable($requested);

        return $asked === [] ? Scopes::grantableIds() : $asked;
    }

    /**
     * Why this member cannot connect an app to this workspace, or null when they can.
     */
    public function refusalFor(User $user, Team $team): ?string
    {
        if (! $user->hasTeamPermission($team, TeamPermission::ConnectMcp)) {
            return 'Your role here cannot connect apps.';
        }

        if (! $this->entitlements->for($team)->allows(Feature::Mcp)) {
            return 'Not included in this workspace\'s plan.';
        }

        return null;
    }

    private static function host(string $uri): string
    {
        $host = parse_url($uri, PHP_URL_HOST);
        $scheme = parse_url($uri, PHP_URL_SCHEME);

        if (! is_string($host) || $host === '') {
            return $uri;
        }

        return in_array($scheme, ['http', 'https'], true) ? $host : "{$scheme}://{$host}";
    }
}
