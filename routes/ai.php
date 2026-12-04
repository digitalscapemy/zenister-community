<?php

use App\Mcp\Admin\Http\AuthenticateAdminMcp;
use App\Mcp\Admin\ZenisterAdminServer;
use App\Mcp\Http\AuthenticateMcp;
use App\Mcp\Http\ConnectedAppsController;
use App\Mcp\Http\EnsureMcpInPlan;
use App\Mcp\OAuth\ApproveAuthorizationController;
use App\Mcp\OAuth\AuthorizationController;
use App\Mcp\OAuth\MetadataController;
use App\Mcp\OAuth\RegisterClientController;
use App\Mcp\ZenisterServer;
use App\Tenancy\ScopeRequestToWorkspace;
use Illuminate\Support\Facades\Route;
use Laravel\Mcp\Facades\Mcp;
use Laravel\Passport\Http\Controllers\AccessTokenController;
use Laravel\Passport\Http\Controllers\DenyAuthorizationController;

/*
| The MCP server and the OAuth 2.1 flow MCP clients use to reach it
| (docs/API.md section 6). Loaded by laravel/mcp without any middleware
| group: every route below names what it needs.
|
| The route names starting with `passport.` and `mcp.oauth.` are the ones
| Passport and laravel/mcp look up; keep them.
*/

// The server. No session, no cookies: an OAuth access token on every request.
// The plan must include MCP for anything at all, listing the tools included.
// Browser clients reach it and the OAuth endpoints across origins: config/cors.php.
Mcp::web('/mcp', ZenisterServer::class)
    ->middleware([AuthenticateMcp::class, ScopeRequestToWorkspace::class.':mcp', EnsureMcpInPlan::class, 'throttle:mcp'])
    ->name('mcp');

// The superadmin server (app/Mcp/Admin): /admin for an AI agent. Same OAuth
// flow; its token carries only `admin:use`, given at the admin consent screen,
// and the person must still be a superadmin on every request.
Mcp::web('/mcp/admin', ZenisterAdminServer::class)
    ->middleware([AuthenticateAdminMcp::class, 'throttle:mcp'])
    ->name('mcp.admin');

// Steps 1 and 2: where a client finds out how to sign in.
Route::get('.well-known/oauth-protected-resource', [MetadataController::class, 'resource'])
    ->name('mcp.oauth.protected-resource');
Route::get('.well-known/oauth-protected-resource/{path}', [MetadataController::class, 'resource'])
    ->where('path', '.*')
    ->name('mcp.oauth.protected-resource.nested');
Route::get('.well-known/oauth-authorization-server', [MetadataController::class, 'server'])
    ->name('mcp.oauth.authorization-server');
Route::get('.well-known/oauth-authorization-server/{path}', [MetadataController::class, 'server'])
    ->where('path', '.*')
    ->name('mcp.oauth.authorization-server.nested');

Route::prefix('oauth')->group(function () {
    // Step 3: the client registers itself.
    Route::post('register', RegisterClientController::class)
        ->middleware('throttle:20,1')
        ->name('mcp.oauth.register');

    // Step 4 and 5: the person signs in, picks a workspace and allows or refuses.
    Route::get('authorize', [AuthorizationController::class, 'authorize'])
        ->middleware('web')
        ->name('passport.authorizations.authorize');

    Route::middleware(['web', 'auth', 'verified'])->group(function () {
        Route::post('authorize', ApproveAuthorizationController::class)
            ->name('passport.authorizations.approve');
        Route::delete('authorize', [DenyAuthorizationController::class, 'deny'])
            ->name('passport.authorizations.deny');
    });

    // Step 6: code for tokens, and refresh.
    Route::post('token', [AccessTokenController::class, 'issueToken'])
        ->middleware('throttle:60,1')
        ->name('passport.token');
});

// Step 7: Settings, "Connected apps".
Route::middleware(['web', 'auth', 'verified'])->prefix('settings/connected-apps')->name('connected-apps.')->group(function () {
    Route::get('/', [ConnectedAppsController::class, 'index'])->name('index');
    Route::delete('{client}', [ConnectedAppsController::class, 'destroy'])->name('destroy');
});
