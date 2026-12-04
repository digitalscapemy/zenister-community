<?php

namespace App\Mcp\OAuth;

use Laravel\Passport\Bridge\Scope;
use Laravel\Passport\Bridge\ScopeRepository as PassportScopeRepository;
use League\OAuth2\Server\Entities\ClientEntityInterface;
use League\OAuth2\Server\Entities\ScopeEntityInterface;

/**
 * Passport's scope repository, taught about the scope that binds a token to
 * one workspace (`ws:{id}`). That scope is not in Passport's list because
 * there is one per workspace.
 *
 * A client cannot give itself a workspace by asking for the scope: the
 * consent screen throws away whatever was asked and writes the one the
 * person picked (ApproveAuthorizationController), and a refresh can only
 * keep scopes the token already had. The same goes for `admin:use`: only
 * the admin consent screen writes it, never any other grant.
 */
class ScopeRepository extends PassportScopeRepository
{
    public function getScopeEntityByIdentifier(string $identifier): ?ScopeEntityInterface
    {
        if ($identifier !== '' && Scopes::isWorkspaceScope($identifier)) {
            return new Scope($identifier);
        }

        return parent::getScopeEntityByIdentifier($identifier);
    }

    public function finalizeScopes(
        array $scopes,
        string $grantType,
        ClientEntityInterface $clientEntity,
        ?string $userIdentifier = null,
        ?string $authCodeId = null,
    ): array {
        $workspace = [];
        $others = [];

        foreach ($scopes as $scope) {
            if (Scopes::isWorkspaceScope($scope->getIdentifier())) {
                $workspace[] = $scope;
            } else {
                $others[] = $scope;
            }
        }

        // Only a person at the consent screen can bind a token to a workspace,
        // or make it a superadmin token.
        if (! in_array($grantType, ['authorization_code', 'refresh_token'], true)) {
            $workspace = [];
            $others = array_values(array_filter($others, fn (ScopeEntityInterface $scope) => $scope->getIdentifier() !== Scopes::ADMIN));
        }

        return [...parent::finalizeScopes($others, $grantType, $clientEntity, $userIdentifier, $authCodeId), ...$workspace];
    }
}
