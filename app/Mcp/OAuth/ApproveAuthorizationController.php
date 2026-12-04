<?php

namespace App\Mcp\OAuth;

use App\Audit\Audit;
use App\Mcp\Admin\AdminMcpAccess;
use App\Models\Team;
use App\Models\User;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Laravel\Passport\Bridge\Scope;
use Laravel\Passport\ClientRepository;
use Laravel\Passport\Http\Controllers\ConvertsPsrResponses;
use Laravel\Passport\Http\Controllers\HandlesOAuthErrors;
use Laravel\Passport\Http\Controllers\RetrievesAuthRequestFromSession;
use League\OAuth2\Server\AuthorizationServer;
use League\OAuth2\Server\RequestTypes\AuthorizationRequestInterface;
use Psr\Http\Message\ResponseInterface;
use Symfony\Component\HttpFoundation\Response;

/**
 * `POST /oauth/authorize`: the person pressed "Allow" on the consent screen.
 *
 * Whatever scopes the client asked for are replaced here by exactly what
 * the person ticked, plus the one workspace they picked (`ws:{id}`). That
 * is the only place a token gets its workspace.
 *
 * A request for the superadmin server (ConsentScreen::isAdminRequest) is
 * answered by `approveAdmin()` instead, and gets exactly `admin:use`.
 */
class ApproveAuthorizationController
{
    use ConvertsPsrResponses, HandlesOAuthErrors, RetrievesAuthRequestFromSession;

    public function __construct(
        private AuthorizationServer $server,
        private ClientRepository $clients,
        private ConsentScreen $consent,
    ) {}

    public function __invoke(Request $request, ResponseInterface $psrResponse): Response|RedirectResponse
    {
        /** @var User $user */
        $user = $request->user();

        $adminPending = is_string($request->input('auth_token'))
            && $request->session()->get(ConsentScreen::ADMIN_SESSION) === $request->input('auth_token');

        if ($request->input('mode') === 'admin' || $adminPending) {
            return $this->approveAdmin($request, $user, $psrResponse, $adminPending);
        }

        $input = $request->validate([
            'auth_token' => ['required', 'string'],
            'workspace' => ['required', 'integer'],
            'scopes' => ['required', 'array', 'min:1'],
            'scopes.*' => ['string', 'in:'.implode(',', Scopes::grantableIds())],
        ], [
            'workspace.required' => 'Choose a workspace.',
            'scopes.required' => 'Allow at least one thing, or cancel.',
        ]);

        $team = $user->teams()->where('teams.id', (int) $input['workspace'])->first();
        $refusal = $team instanceof Team ? $this->consent->refusalFor($user, $team) : 'You are not a member of that workspace.';

        // Checked before the pending request is taken out of the session, so the person can pick again.
        if (! $team instanceof Team || $refusal !== null) {
            return back()->withErrors(['workspace' => $refusal]);
        }

        $authRequest = $this->getAuthRequestFromSession($request);

        // A request for the admin server never becomes a workspace grant.
        if (ConsentScreen::isAdminRequest(self::requestedScopes($authRequest))) {
            return back()->withErrors(['workspace' => 'This app asked for the admin server. Start connecting again.']);
        }

        $offered = $this->consent->offered(self::requestedScopes($authRequest));
        $granted = array_values(array_intersect($offered, $input['scopes']));

        if ($granted === []) {
            $granted = $offered;
        }

        $scopes = [new Scope(Scopes::MCP)];

        foreach ($granted as $id) {
            if ($id !== '') {
                $scopes[] = new Scope($id);
            }
        }

        $scopes[] = new Scope(Scopes::forWorkspace($team));

        $authRequest->setScopes($scopes);
        $authRequest->setAuthorizationApproved(true);

        $clientId = $authRequest->getClient()->getIdentifier();

        Audit::record('mcp.app.connected', ['oauth_client', $clientId], [
            'app' => $this->clients->find($clientId)?->name,
            'scopes' => $granted,
        ], $team);

        return $this->withErrorHandling(fn () => $this->convertResponse(
            $this->server->completeAuthorizationRequest($authRequest, $psrResponse),
        ));
    }

    /**
     * The admin variant: the person allows an app to act as them, a
     * superadmin, on `/mcp/admin`. The token gets exactly `admin:use`:
     * no `mcp:use`, no workspace, whatever the client asked for.
     */
    private function approveAdmin(Request $request, User $user, ResponseInterface $psrResponse, bool $adminPending): Response|RedirectResponse
    {
        $request->validate(['auth_token' => ['required', 'string']]);

        // Only the request the admin consent screen was shown for can be answered this way.
        if (! $adminPending) {
            return back()->withErrors(['admin' => 'This app did not ask for the admin server. Start connecting again.']);
        }

        // Checked again here, not only when the screen was shown.
        if (! AdminMcpAccess::atConsent($user)) {
            return back()->withErrors(['admin' => 'Only a Zenister superadmin with two-factor authentication on can connect an app to the admin server.']);
        }

        $authRequest = $this->getAuthRequestFromSession($request);
        $request->session()->forget(ConsentScreen::ADMIN_SESSION);

        $authRequest->setScopes([new Scope(Scopes::ADMIN)]);
        $authRequest->setAuthorizationApproved(true);

        $clientId = $authRequest->getClient()->getIdentifier();

        Audit::admin('mcp.admin_app.connected', ['oauth_client', $clientId], [
            'app' => $this->clients->find($clientId)?->name,
            'scopes' => [Scopes::ADMIN],
        ], summary: $this->clients->find($clientId)?->name, by: $user);

        return $this->withErrorHandling(fn () => $this->convertResponse(
            $this->server->completeAuthorizationRequest($authRequest, $psrResponse),
        ));
    }

    /**
     * @return list<string>
     */
    private static function requestedScopes(AuthorizationRequestInterface $authRequest): array
    {
        return array_values(array_map(fn ($scope) => $scope->getIdentifier(), $authRequest->getScopes()));
    }
}
