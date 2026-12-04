<?php

namespace App\Http\Controllers;

use App\Models\Channel;
use App\Models\TeamInvitation;
use App\Posts\ScheduleTime;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

class PlanController extends Controller
{
    public function __invoke(Request $request): Response
    {
        $email = strtolower($request->user()->email);

        $pendingInvitations = TeamInvitation::query()
            ->with(['inviter', 'team'])
            ->whereRaw('LOWER(email) = ?', [$email])
            ->whereNull('accepted_at')
            ->where(fn ($query) => $query
                ->whereNull('expires_at')
                ->orWhere('expires_at', '>=', now()))
            ->latest()
            ->get()
            ->map(fn (TeamInvitation $invitation) => [
                // How the app addresses it (accept, decline). Not the emailed token.
                'id' => $invitation->id,
                'inviterName' => $invitation->inviter->name,
                'team' => [
                    'name' => $invitation->team->name,
                    'slug' => $invitation->team->slug,
                ],
            ]);

        return Inertia::render('plan', [
            'pendingInvitations' => $pendingInvitations,
            // Days and times on Plan are shown in the workspace's timezone.
            'timezone' => $request->user()->currentTeam === null ? 'UTC' : ScheduleTime::zone($request->user()->currentTeam),
            // Drives the first "start here" step.
            'connectedChannels' => Channel::query()
                ->where('team_id', $request->user()->currentTeam?->id)
                ->connected()
                ->count(),
        ]);
    }
}
