<?php

namespace App\Notifications;

use App\Entitlements\Limit;
use App\Entitlements\UsageMeter;
use App\Models\Team;
use App\Notifications\Billing\UsageNearLimitNotification;
use DateTimeInterface;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Throwable;

/**
 * The "80% of a plan limit is used" notice, for the limits counted per
 * month (posts, API calls). Called by `TeamEntitlements::reserve()` right
 * after usage went up.
 *
 * Said once per workspace, limit and month: the first reservation that
 * finds the counter at or over 80% claims `usage_counters.notified_80_at`
 * in one statement, so two requests at once cannot both send it. A new
 * month has a new counter row, and with it a new notice.
 */
class UsageNotices
{
    /** Share of a limit, in percent, at which its people are told. */
    public const THRESHOLD = 80;

    public function __construct(private UsageMeter $meter) {}

    /**
     * @param  int|null  $allowed  The limit; null = unlimited, nothing to say.
     */
    public function afterReserve(Team $team, Limit $limit, ?int $allowed, ?DateTimeInterface $at = null): void
    {
        if ($allowed === null || $allowed <= 0) {
            return;
        }

        try {
            $counter = DB::table('usage_counters')
                ->where('team_id', $team->id)
                ->where('metric', $limit->value)
                ->where('period_start', $this->meter->periodStart($at, $team));

            $claimed = (clone $counter)
                ->whereNull('notified_80_at')
                ->whereRaw('used * 100 >= ?', [$allowed * self::THRESHOLD])
                ->update(['notified_80_at' => now()]);

            if ($claimed !== 1) {
                return;
            }

            $used = (int) $counter->value('used');
            $resetsOn = $this->meter->periodEnd($at, $team)->toDateString();

            // Inside a transaction (scheduling a post) the claim is undone with it, and so is the notice.
            DB::afterCommit(fn () => rescue(fn () => Notification::send(
                Recipients::managers($team->id),
                new UsageNearLimitNotification($team, $limit, $used, $allowed, $resetsOn),
            )));
        } catch (Throwable $e) {
            // A notice must never get in the way of what the usage was for.
            report($e);
        }
    }
}
