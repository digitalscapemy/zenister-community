<?php

namespace App\Filament\Support;

use App\Models\User;
use Illuminate\Auth\Access\Response;
use Illuminate\Database\Eloquent\Model;
use UnitEnum;

/**
 * Authorization for resources in the superadmin panel.
 *
 * Only superadmins get into /admin (User::canAccessPanel()), and the app's
 * model policies answer a different question: what a workspace member may
 * do. So a resource here does not ask those policies. It checks again that
 * the person is a superadmin, then allows only the abilities it lists.
 *
 * Every Filament check (`can*()`, page access, built-in actions) goes
 * through getAuthorizationResponse(), so this is the one place to look.
 */
trait AuthorizesAsSuperadmin
{
    /**
     * Policy-style ability names this resource allows: viewAny, view,
     * create, update, delete, deleteAny, ...
     *
     * @return list<string>
     */
    abstract protected static function abilities(?Model $record): array;

    /**
     * Whether this resource belongs in this edition. Billing resources are
     * off on a self-hosted copy (App\Support\Cloud), so they are hidden.
     */
    protected static function inEdition(): bool
    {
        return true;
    }

    public static function getAuthorizationResponse(string|UnitEnum $action, ?Model $record = null): Response
    {
        $user = auth()->user();

        if (! $user instanceof User || ! $user->canAccessAdmin() || ! static::inEdition()) {
            return Response::deny();
        }

        $ability = $action instanceof UnitEnum ? $action->name : $action;

        return in_array($ability, static::abilities($record), true)
            ? Response::allow()
            : Response::deny();
    }
}
