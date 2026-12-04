<?php

namespace App\Enums;

/**
 * Where a subscription stands. Stored in `subscriptions.status`; changed
 * only by App\Billing\Subscriptions.
 *
 * There is no "restricted" (read-only) state. A plan whose payment keeps
 * failing is `past_due` for the grace period and then `expired`: the
 * workspace moves to the default plan, and what it has more of than that
 * plan allows is paused or held, not deleted
 * (App\Entitlements\PlanEnforcement).
 */
enum SubscriptionStatus: string
{
    case Trialing = 'trialing';
    case Active = 'active';
    /** A renewal could not be paid. The plan stays for the grace period, then ends (`Expired`). */
    case PastDue = 'past_due';
    case Canceled = 'canceled';
    case Expired = 'expired';

    /**
     * Statuses that end a subscription. A team has at most one subscription
     * outside these.
     *
     * @return array<int, self>
     */
    public static function ended(): array
    {
        return [self::Canceled, self::Expired];
    }

    /**
     * Determine if the subscription still ties the team to its plan.
     */
    public function isLive(): bool
    {
        return ! in_array($this, self::ended(), true);
    }
}
