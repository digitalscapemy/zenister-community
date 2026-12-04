<?php

namespace App\Inbox;

use App\Models\InboxThread;
use Illuminate\Database\Eloquent\Builder;

/**
 * The three places a conversation can be for the team, as query
 * conditions, so the list, its counts and the badge on the navigation
 * rail always agree:
 *
 *   - open     status `open` and not snoozed (or the snooze is over),
 *   - snoozed  status `open` with `snoozed_until` still ahead,
 *   - done     status `done`.
 *
 * A snooze ends by the clock alone. A conversation that came back keeps
 * its `snoozed_until` (now in the past) until somebody opens it, and
 * counts as unread until then.
 */
final class ThreadQueries
{
    public const OPEN = 'open';

    public const SNOOZED = 'snoozed';

    public const DONE = 'done';

    /**
     * @param  Builder<InboxThread>  $query
     * @return Builder<InboxThread>
     */
    public static function open(Builder $query): Builder
    {
        return $query
            ->where('status', ThreadStatus::Open->value)
            ->where(fn (Builder $query) => $query->whereNull('snoozed_until')->orWhere('snoozed_until', '<=', now()));
    }

    /**
     * @param  Builder<InboxThread>  $query
     * @return Builder<InboxThread>
     */
    public static function snoozed(Builder $query): Builder
    {
        return $query->where('status', ThreadStatus::Open->value)->where('snoozed_until', '>', now());
    }

    /**
     * Something new to look at: an unread message, or back from a snooze.
     *
     * @param  Builder<InboxThread>  $query
     * @return Builder<InboxThread>
     */
    public static function unread(Builder $query): Builder
    {
        return $query->where(fn (Builder $query) => $query
            ->where('unread_count', '>', 0)
            ->orWhere(fn (Builder $query) => $query->whereNotNull('snoozed_until')->where('snoozed_until', '<=', now())));
    }

    /**
     * The number on the Inbox item of the navigation rail: open
     * conversations with something unread.
     */
    public static function unreadCount(int $teamId): int
    {
        return self::unread(self::open(InboxThread::query()->where('team_id', $teamId)))->count();
    }
}
