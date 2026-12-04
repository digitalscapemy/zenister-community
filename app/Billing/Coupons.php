<?php

namespace App\Billing;

use App\Billing\Exceptions\BillingException;
use App\Models\Coupon;
use App\Models\CouponRedemption;
use App\Models\PlanPrice;
use App\Models\Subscription;
use App\Models\Team;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use DateTimeInterface;
use Illuminate\Support\Facades\DB;

/**
 * Coupon rules: who may use a code, for what, and for how long it discounts.
 */
class Coupons
{
    /**
     * Find a code and make sure this workspace may use it on this price.
     *
     * @throws BillingException
     */
    public function resolve(string $code, Team $team, PlanPrice $price): Coupon
    {
        $coupon = Coupon::findByCode($code);

        if ($coupon === null || $coupon->status !== 'active') {
            throw new BillingException('This coupon code is not valid.', 'coupon');
        }

        if ($coupon->starts_at !== null && $coupon->starts_at->isFuture()) {
            throw new BillingException('This coupon cannot be used yet.', 'coupon');
        }

        if ($coupon->expires_at !== null && $coupon->expires_at->isPast()) {
            throw new BillingException('This coupon has expired.', 'coupon');
        }

        if (CouponRedemption::query()->where(['coupon_id' => $coupon->id, 'team_id' => $team->id])->exists()) {
            throw new BillingException('This workspace has already used this coupon.', 'coupon');
        }

        if ($coupon->max_redemptions !== null && $coupon->times_redeemed >= $coupon->max_redemptions) {
            throw new BillingException('This coupon has been used as many times as it allows.', 'coupon');
        }

        if ($coupon->plan_ids !== null && ! in_array($price->plan_id, $coupon->plan_ids, true)) {
            throw new BillingException('This coupon does not apply to the '.$price->plan->name.' plan.', 'coupon');
        }

        if (! $coupon->isPercent() && strtoupper((string) $coupon->currency) !== strtoupper($price->currency)) {
            throw new BillingException('This coupon only applies to prices in '.$coupon->currency.'.', 'coupon');
        }

        return $coupon;
    }

    /**
     * Count a workspace's use of a coupon. Safe to repeat: a workspace is
     * counted once. Returns false when the coupon ran out in the meantime.
     */
    public function redeem(Coupon $coupon, Team $team, ?Subscription $subscription = null): bool
    {
        return DB::transaction(function () use ($coupon, $team, $subscription): bool {
            if (CouponRedemption::query()->where(['coupon_id' => $coupon->id, 'team_id' => $team->id])->exists()) {
                return true;
            }

            // The limit is checked in the same statement that counts, so two
            // workspaces cannot both take the last use.
            $counted = Coupon::query()
                ->whereKey($coupon->id)
                ->where(fn ($query) => $query->whereNull('max_redemptions')->orWhereColumn('times_redeemed', '<', 'max_redemptions'))
                ->increment('times_redeemed');

            if ($counted === 0) {
                return false;
            }

            CouponRedemption::query()->create([
                'coupon_id' => $coupon->id,
                'team_id' => $team->id,
                'subscription_id' => $subscription?->id,
                'redeemed_at' => now(),
            ]);

            return true;
        });
    }

    /**
     * Until when a coupon discounts a subscription it is put on at `$from`.
     * Null: for as long as the subscription lasts.
     */
    public function endsAt(Coupon $coupon, DateTimeInterface $from): ?CarbonInterface
    {
        return $coupon->duration === Coupon::REPEATING
            ? CarbonImmutable::instance($from)->addMonthsNoOverflow(max(1, (int) $coupon->duration_months))
            : null;
    }

    /**
     * The coupon that discounts an invoice issued for the subscription at
     * `$at`, if one is still running.
     */
    public function activeFor(Subscription $subscription, ?DateTimeInterface $at = null): ?Coupon
    {
        if ($subscription->coupon_id === null) {
            return null;
        }

        if ($subscription->coupon_ends_at !== null && $subscription->coupon_ends_at->getTimestamp() <= ($at ?? now())->getTimestamp()) {
            return null;
        }

        return $subscription->coupon;
    }
}
