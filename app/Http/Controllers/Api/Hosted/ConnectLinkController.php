<?php

namespace App\Http\Controllers\Api\Hosted;

use App\Enums\TeamPermission;
use App\Http\Controllers\Controller;
use App\Models\Team;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * `GET /connect-links/{platform}`: where a connect link leads
 * (App\Api\Links\ConnectLinks).
 *
 * The route checks the signature and its expiry, and that somebody is
 * signed in (a guest signs in first and comes back). The link proves only
 * that an API key or an agent of this workspace asked for it. Who is
 * allowed to connect is asked of the person who opened it, here and again
 * by the start it hands over to (`connect.redirect`, then
 * App\Actions\Channels\StartConnect): a member of that workspace whose
 * role may connect channels.
 */
class ConnectLinkController extends Controller
{
    public function __invoke(Request $request, string $platform): RedirectResponse
    {
        $user = $request->user() ?? abort(403);
        $slug = $request->query('workspace');
        $channel = $request->query('channel');

        $team = is_string($slug) && $slug !== '' ? Team::query()->where('slug', $slug)->first() : null;

        abort_if($team === null || ! $user->belongsToTeam($team), 403, 'This link is for a workspace you are not a member of.');
        abort_unless($user->hasTeamPermission($team, TeamPermission::ConnectChannels), 403, 'Your role in this workspace cannot connect channels.');

        return redirect()->route('connect.redirect', array_filter([
            'platform' => $platform,
            'workspace' => $team->slug,
            'channel' => is_string($channel) && $channel !== '' ? $channel : null,
        ]));
    }
}
