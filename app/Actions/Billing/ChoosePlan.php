<?php

namespace App\Actions\Billing;

use App\Billing\Coupons;
use App\Billing\Data\Outcome;
use App\Billing\Data\ReturnUrls;
use App\Billing\Exceptions\BillingException;
use App\Billing\GatewayRegistry;
use App\Billing\Subscriptions;
use App\Enums\PlanStatus;
use App\Enums\SubscriptionStatus;
use App\Models\BillingCheckout;
use App\Models\BillingCustomer;
use App\Models\PlanPrice;
use App\Models\Team;
use App\Models\User;
use Closure;

/**
 * A workspace owner picked a plan in the plan picker. What that means
 * depends on where the workspace stands:
 *
 *   on the free plan      a free trial (when the plan has one and the workspace
 *                         never had one), or checkout at a gateway
 *   on a trial            checkout at a gateway
 *   on a paid plan        an upgrade charged now, or a downgrade at period end
 *
 * preview() says which, with the sums, before anything happens; handle() does it.
 */
class ChoosePlan
{
    public const TRIAL = 'trial';

    public const CHECKOUT = 'checkout';

    public const UPGRADE = 'upgrade';

    public const DOWNGRADE = 'downgrade';

    public function __construct(
        private Subscriptions $subscriptions,
        private GatewayRegistry $gateways,
        private Coupons $coupons,
    ) {}

    /**
     * What choosing this price would do, for the confirmation dialog.
     *
     * @return array<string, mixed>
     *
     * @throws BillingException
     */
    public function preview(Team $team, PlanPrice $price, ?string $gateway = null, ?string $couponCode = null): array
    {
        $this->assertOffered($price);

        $current = $this->subscriptions->current($team);

        $base = [
            'price_id' => $price->id,
            'plan' => $price->plan->name,
            'interval' => $price->interval,
            'currency' => $price->currency,
            'amount_minor' => $price->amount_minor,
        ];

        if ($current !== null && $current->isPaid()) {
            $change = $this->subscriptions->previewChange($current, $price);
            $gatewayKey = $current->gateway;
            $drives = $this->gateways->has($gatewayKey) && $this->gateways->get($gatewayKey)->drivesRenewals();

            return [
                ...$base,
                'mode' => $change->isUpgrade() ? self::UPGRADE : self::DOWNGRADE,
                'from_plan' => $change->from->plan->name,
                ...$change->toArray(),
                'gateway' => $gatewayKey,
                'gateways' => [],
                'trial_days' => null,
                // The card is charged where it is saved; without one the owner pays on the hosted page.
                'redirects' => $change->isUpgrade() && ! $drives && ($change->quote->total ?? 0) > 0
                    && ! BillingCustomer::for($team)->hasPaymentMethod($gatewayKey),
                // A gateway that runs the subscription does the final sums itself.
                'estimate' => $change->isUpgrade() && $drives,
                'coupon_error' => null,
            ];
        }

        $available = $this->gateways->for($price->currency);
        $chosen = $available === [] ? null : $this->gateways->choose($price->currency, $gateway);

        $coupon = null;
        $couponError = null;

        if (filled($couponCode)) {
            try {
                $coupon = $this->coupons->resolve((string) $couponCode, $team, $price);
            } catch (BillingException $e) {
                $couponError = $e->getMessage();
            }
        }

        return [
            ...$base,
            'mode' => self::CHECKOUT,
            'quote' => $this->subscriptions->quote($team, $price, $coupon)->toArray(),
            'effective_at' => now()->toIso8601String(),
            'gateway' => $chosen?->key(),
            'gateways' => array_map(fn ($option): array => [
                'key' => $option->key(),
                'label' => $option->label(),
                'description' => $option->description(),
            ], $available),
            'trial_days' => $this->trialDays($team, $price),
            'redirects' => true,
            'estimate' => false,
            'coupon_error' => $couponError,
        ];
    }

    /**
     * Do it.
     *
     * @param  Closure(BillingCheckout): ReturnUrls  $urls
     *
     * @throws BillingException
     */
    public function handle(Team $team, PlanPrice $price, ?User $user, Closure $urls, ?string $gateway = null, ?string $couponCode = null, bool $trial = false): Outcome
    {
        $this->assertOffered($price);

        $current = $this->subscriptions->current($team);

        if ($current !== null && $current->isPaid()) {
            return $this->subscriptions->changePlan($current, $price, $user, $urls);
        }

        if ($trial) {
            $subscription = $this->subscriptions->startTrial($team, $price);

            return Outcome::done("Your {$price->plan->name} trial has started. It runs until {$subscription->trial_ends_at?->format('j F Y')}.");
        }

        $coupon = filled($couponCode) ? $this->coupons->resolve((string) $couponCode, $team, $price) : null;

        return $this->subscriptions->checkout($team, $price, $gateway, $coupon, $user, $urls);
    }

    /**
     * How many trial days this workspace would get on the plan; null when none.
     */
    public function trialDays(Team $team, PlanPrice $price): ?int
    {
        $current = $this->subscriptions->current($team);

        if ($price->plan->trial_days <= 0 || BillingCustomer::for($team)->trial_used_at !== null) {
            return null;
        }

        if ($current !== null && ($current->isPaid() || $current->status === SubscriptionStatus::Trialing)) {
            return null;
        }

        return $price->plan->trial_days;
    }

    /**
     * Only public, active plans are for sale in the picker.
     *
     * @throws BillingException
     */
    private function assertOffered(PlanPrice $price): void
    {
        $plan = $price->plan;

        if ($price->status !== 'active' || $plan->status !== PlanStatus::Active || ! $plan->is_public || $price->amount_minor <= 0) {
            throw new BillingException('This plan is not available.');
        }
    }
}
