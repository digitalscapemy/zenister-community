<?php

namespace App\Posts;

use App\Entitlements\Entitlements;
use App\Entitlements\Limit;
use App\Exceptions\PlanLimitReached;
use App\Models\PostTarget;
use App\Models\Team;
use Carbon\CarbonImmutable;
use DateTimeInterface;

/**
 * "Posts per month": one per target channel that leaves draft, against the
 * calendar month its time falls in, in the workspace's timezone (owner
 * decision 7). The month a target reserved is kept on it (`usage_period`),
 * so giving it back never guesses.
 */
class PostQuota
{
    public function __construct(private Entitlements $entitlements) {}

    /**
     * The quota month an instant falls in for a workspace: midnight on its
     * first day, in the workspace's timezone. `toDateString()` of it is the
     * month's key ("2026-12-01"), the same one the meter counts under
     * (UsageMeter cuts months in the workspace's timezone too).
     */
    public function period(Team $team, DateTimeInterface $at): CarbonImmutable
    {
        return CarbonImmutable::instance($at)->setTimezone(ScheduleTime::zone($team))->startOfMonth();
    }

    /**
     * Reserve one for a target going out at `$at` and remember the month on
     * it. The caller saves the target.
     *
     * @throws PlanLimitReached
     */
    public function reserve(Team $team, PostTarget $target, DateTimeInterface $at): void
    {
        // A post made with a test API key never reaches a platform, so it does not count.
        if (! $target->post->livemode) {
            return;
        }

        $period = $this->period($team, $at);

        if ($target->usage_period !== null) {
            if ($target->usage_period->toDateString() === $period->toDateString()) {
                return;
            }

            $this->release($team, $target);
        }

        $this->entitlements->for($team)->reserve(Limit::PostsMonthly, 1, $period);

        // The month's key, as a plain date: it is not an instant.
        $target->setAttribute('usage_period', $period->toDateString());
    }

    /**
     * Give back what a target reserved, if anything. The caller saves the target.
     */
    public function release(Team $team, PostTarget $target): void
    {
        if ($target->usage_period === null) {
            return;
        }

        $this->entitlements->for($team)->release(
            Limit::PostsMonthly,
            1,
            // An instant inside that month for the workspace: its first midnight.
            CarbonImmutable::parse($target->usage_period->toDateString(), ScheduleTime::zone($team)),
        );

        $target->usage_period = null;
    }
}
