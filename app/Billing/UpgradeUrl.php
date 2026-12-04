<?php

namespace App\Billing;

use App\Models\Team;
use Illuminate\Http\Request;

/**
 * Where a workspace changes its plan: the Plan and billing screen, at the
 * plan picker. This is the `upgrade_url` of every 402 answer and the link
 * behind every "upgrade" message.
 *
 *     UpgradeUrl::for($team);      // when the workspace is known
 *     UpgradeUrl::current();       // the workspace of the request being answered
 */
final class UpgradeUrl
{
    /** The id of the plan picker on the billing screen. */
    public const ANCHOR = 'plans';

    /**
     * The absolute URL of the plan picker of a workspace.
     */
    public static function for(Team $team): string
    {
        return route('billing.show', ['team' => $team->slug]).'#'.self::ANCHOR;
    }

    /**
     * The same for the workspace a request is about: the one in its path
     * (settings pages), else the one the signed-in user is working in. Null when the request
     * names no workspace (a job, a command, a guest).
     */
    public static function current(?Request $request = null): ?string
    {
        $request ??= request();

        $team = $request->route('team');

        if (is_string($team) && $team !== '') {
            $team = Team::query()->where('slug', $team)->first();
        }

        if (! $team instanceof Team) {
            $team = $request->user()?->currentTeam;
        }

        return $team instanceof Team ? self::for($team) : null;
    }
}
