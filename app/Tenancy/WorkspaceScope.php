<?php

namespace App\Tenancy;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Scope;

/**
 * Confines every query on a workspace-owned model to the workspace of the
 * current request, when there is one (App\Tenancy\CurrentWorkspace).
 *
 * The safety net under the hand-written `where('team_id', …)`: a query
 * that forgets it finds nothing of another workspace instead of everything.
 *
 * @template TModel of Model
 *
 * @implements Scope<TModel>
 */
final class WorkspaceScope implements Scope
{
    /**
     * @param  Builder<covariant TModel>  $builder
     * @param  TModel  $model
     */
    public function apply(Builder $builder, Model $model): void
    {
        $teamId = CurrentWorkspace::id();

        if ($teamId !== null) {
            $builder->where($model->qualifyColumn('team_id'), $teamId);
        }
    }
}
