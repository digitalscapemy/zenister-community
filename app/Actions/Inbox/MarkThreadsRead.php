<?php

namespace App\Actions\Inbox;

use App\Enums\TeamPermission;
use App\Models\InboxThread;
use App\Models\Team;
use App\Models\User;

/**
 * Read conversations, for the whole team: the unread count goes to zero,
 * and a conversation that came back from a snooze stops asking for
 * attention. A snooze that is still running is left alone.
 *
 * Only for people who work in the inbox (`inbox:assign-self` and up):
 * someone who may only look does not clear it for the others. Reading is
 * not a change the list sorts or syncs by, so `updated_at` stays.
 */
class MarkThreadsRead
{
    /**
     * @param  list<string>  $threadIds
     * @return int How many conversations changed.
     */
    public function handle(Team $team, User $by, array $threadIds): int
    {
        if ($threadIds === [] || ! $by->hasTeamPermission($team, TeamPermission::AssignInboxToSelf)) {
            return 0;
        }

        $threads = fn () => InboxThread::query()->where('team_id', $team->id)->whereIn('id', $threadIds);

        $read = $threads()->where('unread_count', '>', 0)->toBase()->update(['unread_count' => 0]);
        $back = $threads()->whereNotNull('snoozed_until')->where('snoozed_until', '<=', now())->toBase()->update(['snoozed_until' => null, 'snoozed_by' => null]);

        return max($read, $back);
    }
}
