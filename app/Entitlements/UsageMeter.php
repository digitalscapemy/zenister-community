<?php

namespace App\Entitlements;

use App\Models\Media;
use App\Models\Team;
use App\Posts\ScheduleTime;
use Carbon\CarbonImmutable;
use DateTimeInterface;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Answers "how much has this team used".
 *
 * Two kinds of limits, counted two ways:
 * - stock (channels, members, active flows, storage): read from the tables
 *   that hold the things, so there is no counter that can drift;
 * - metered (posts per month, API calls per month): a row per team, metric
 *   and calendar month in `usage_counters`, changed atomically.
 *
 * "Posts per month" counts one per target channel of a post that leaves
 * draft, against the calendar month it is scheduled in.
 *
 * A month is a calendar month in the WORKSPACE's timezone, for every
 * metered limit: a workspace in Kuala Lumpur starts its new month at
 * midnight there, not at midnight UTC. A counter row is keyed by the first
 * day of that month as a date (`period_start`), which is what rows were
 * keyed by before as well, when months were cut in the application's
 * timezone. So counters that already exist need no conversion: outside the
 * few hours around a month's end where the two calendars disagree, the
 * same row is read; inside them a workspace's new month simply starts when
 * its own calendar says so.
 */
class UsageMeter
{
    private const TABLE = 'usage_counters';

    /**
     * Current usage for a limit. For metered limits, `$at` picks the month.
     */
    public function used(Team $team, Limit $limit, ?DateTimeInterface $at = null): int
    {
        if ($limit->isMetered()) {
            return (int) $this->counter($team, $limit, $at)->value('used');
        }

        return match ($limit) {
            Limit::Members => $team->memberships()->count(),
            // Every channel that is still connected, whatever its health.
            Limit::Channels => DB::table('channels')->where('team_id', $team->id)->whereNull('disconnected_at')->count(),
            // Bytes of every file that is not deleted or failed, with its
            // thumbnail or poster. An open upload counts with its declared
            // size (see Media::scopeCountedForStorage).
            Limit::MediaStorage => (int) DB::table('media')
                ->where('team_id', $team->id)
                ->whereNull('deleted_at')
                ->where('status', '!=', 'failed')
                ->sum(DB::raw(Media::STORAGE_BYTES)),
            // Flows that are switched on. Paused ones, and ones Zenister paused, do not count.
            Limit::ActiveFlows => DB::table('flows')
                ->where('team_id', $team->id)
                ->whereNull('deleted_at')
                ->where('status', 'active')
                ->count(),
            // Every workspace the owner of this one owns, this one included.
            Limit::Workspaces => DB::table('teams')
                ->whereNull('deleted_at')
                ->whereIn('id', DB::table('team_members')
                    ->where('role', 'owner')
                    ->whereIn('user_id', DB::table('team_members')->where('team_id', $team->id)->where('role', 'owner')->select('user_id'))
                    ->select('team_id'))
                ->count(),
            default => 0,
        };
    }

    /**
     * Add to a metered counter if the result stays within `$allowed`
     * (null = unlimited). Check and increment happen in one statement, so
     * concurrent requests cannot overshoot. Returns false when it would not fit.
     */
    public function reserve(Team $team, Limit $limit, int $amount, ?int $allowed, ?DateTimeInterface $at = null): bool
    {
        if ($amount <= 0) {
            return true;
        }

        DB::table(self::TABLE)->insertOrIgnore([
            'team_id' => $team->id,
            'metric' => $limit->value,
            'period_start' => $this->periodStart($at, $team),
            'used' => 0,
            'updated_at' => now(),
        ]);

        $updated = $this->counter($team, $limit, $at)
            ->when($allowed !== null, fn (Builder $query) => $query->whereRaw('used + ? <= ?', [$amount, $allowed]))
            ->increment('used', $amount, ['updated_at' => now()]);

        return $updated > 0;
    }

    /**
     * Give back a reservation, e.g. a scheduled target returned to draft.
     */
    public function release(Team $team, Limit $limit, int $amount, ?DateTimeInterface $at = null): void
    {
        if ($amount <= 0) {
            return;
        }

        DB::update(
            'update usage_counters set used = case when used >= ? then used - ? else 0 end, updated_at = ? where team_id = ? and metric = ? and period_start = ?',
            [$amount, $amount, now(), $team->id, $limit->value, $this->periodStart($at, $team)],
        );
    }

    /**
     * First day of the calendar month the instant `$at` (default: now)
     * falls in, in the workspace's timezone. This date is the key of the
     * month's counter row.
     *
     * Always pass the workspace. Without one (a screen that is about every
     * workspace at once) the application's timezone is used.
     */
    public function periodStart(?DateTimeInterface $at = null, ?Team $team = null): string
    {
        return CarbonImmutable::instance($at ?? now())
            ->setTimezone($this->zone($team))
            ->startOfMonth()
            ->toDateString();
    }

    /**
     * The instant the metered period of `$at` ends and counters start
     * again: midnight on the first of the next month, in the workspace's
     * timezone.
     */
    public function periodEnd(?DateTimeInterface $at = null, ?Team $team = null): CarbonImmutable
    {
        return CarbonImmutable::parse($this->periodStart($at, $team), $this->zone($team))->addMonth();
    }

    /**
     * The timezone a workspace's months are cut in: its own when it is a
     * real one, else UTC; the application's when no workspace is given.
     */
    public function zone(?Team $team = null): string
    {
        return $team === null ? (string) config('app.timezone') : ScheduleTime::zone($team);
    }

    private function counter(Team $team, Limit $limit, ?DateTimeInterface $at): Builder
    {
        return DB::table(self::TABLE)
            ->where('team_id', $team->id)
            ->where('metric', $limit->value)
            ->where('period_start', $this->periodStart($at, $team));
    }
}
