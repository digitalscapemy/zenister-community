<?php

namespace App\Http\Controllers\Inbox;

use App\Billing\UpgradeUrl;
use App\Entitlements\Entitlements;
use App\Entitlements\Feature;
use App\Enums\ChannelStatus;
use App\Enums\TeamPermission;
use App\Http\Controllers\Controller;
use App\Http\Controllers\Inbox\Concerns\ResolvesInbox;
use App\Inbox\InboxPresenter;
use App\Inbox\InboxSources;
use App\Models\Channel;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;
use Inertia\Response;

/**
 * The Inbox screen (the product spec section 3.4). The page gets what is
 * needed to draw the frame: which channels have an inbox, who can be
 * assigned. Threads and messages are read as JSON by the page itself, so it
 * can keep itself up to date.
 */
class InboxPageController extends Controller
{
    use ResolvesInbox;

    public function __invoke(Request $request, Entitlements $entitlements, InboxSources $sources): Response
    {
        Gate::authorize('workspace', TeamPermission::ViewInbox);

        $team = $this->team($request);

        // Not in the plan: the screen says so and reads nothing.
        if (! $entitlements->for($team)->allows(Feature::Inbox)) {
            return Inertia::render('inbox', ['locked' => true, 'upgradeUrl' => UpgradeUrl::for($team)]);
        }

        $enabled = $sources->enabledPlatforms();

        $channels = Channel::query()
            ->where('team_id', $team->id)
            ->connected()
            ->orderBy('position')
            ->orderBy('created_at')
            ->get()
            ->map(function (Channel $channel) use ($sources, $enabled) {
                $supported = in_array($channel->platform, $enabled, true) && $sources->appliesTo($channel);

                return [
                    ...InboxPresenter::channel($channel),
                    // ready | reconnect (connected without the inbox permissions, or needs a reconnect anyway) | none (the platform has no inbox)
                    'inbox' => match (true) {
                        ! $supported => 'none',
                        $channel->status === ChannelStatus::ReconnectRequired || $sources->needsReconnect($channel) => 'reconnect',
                        default => 'ready',
                    },
                    'kinds' => array_map(fn ($kind) => $kind->value, $supported ? $sources->kindsFor($channel) : []),
                ];
            })
            ->values();

        $thread = $request->query('thread');

        return Inertia::render('inbox', [
            'locked' => false,
            'channels' => $channels,
            // The platforms an inbox can come from, for the "no channel with an inbox" state.
            'platforms' => array_map(fn (string $platform) => [
                'platform' => $platform,
                'name' => InboxPresenter::platformName($platform),
                'kinds' => array_keys($sources->manifest($platform)->kinds ?? []),
            ], $enabled),
            // Everyone who can see the inbox can have a conversation assigned.
            'members' => $team->members()
                ->orderBy('name')
                ->get()
                ->filter(fn (User $member) => $member->hasTeamPermission($team, TeamPermission::ViewInbox))
                ->map(fn (User $member) => InboxPresenter::member($member))
                ->values(),
            'me' => $request->user()->id,
            'initialThread' => is_string($thread) && preg_match('/^[0-9a-f-]{36}$/i', $thread) === 1 ? $thread : null,
        ]);
    }
}
