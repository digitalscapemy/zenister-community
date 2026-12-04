<?php

namespace App\Models\Concerns;

use App\Tenancy\CurrentWorkspace;
use App\Tenancy\WorkspaceScope;
use Illuminate\Database\Eloquent\Model;
use LogicException;

/**
 * For models with a `team_id`: while a request is bound to a workspace
 * (App\Tenancy\CurrentWorkspace), queries only see that workspace's rows
 * and a row cannot be created for another one.
 *
 * Code that must look across workspaces inside a request says so:
 * `CurrentWorkspace::without(fn () => …)` or
 * `->withoutGlobalScope(WorkspaceScope::class)`.
 *
 * @mixin Model
 */
trait BelongsToWorkspace
{
    public static function bootBelongsToWorkspace(): void
    {
        static::addGlobalScope(new WorkspaceScope);

        static::creating(function (Model $model): void {
            $teamId = CurrentWorkspace::id();
            $own = $model->getAttribute('team_id');

            if ($teamId !== null && $own !== null && (int) $own !== $teamId) {
                throw new LogicException(sprintf(
                    'Refusing to create a %s for workspace %d inside a request bound to workspace %d.',
                    class_basename($model), (int) $own, $teamId,
                ));
            }
        });
    }
}
