<?php

namespace App\Billing;

use App\Actions\Billing\AssignPlan;
use App\Audit\Audit;
use App\Billing\Data\ChargeResult;
use App\Billing\Data\GatewayEvent;
use App\Billing\Data\Outcome;
use App\Billing\Data\PlanChange;
use App\Billing\Data\Quote;
use App\Billing\Data\ReturnUrls;
use App\Billing\Exceptions\BillingException;
use App\Billing\Exceptions\GatewayException;
use App\Entitlements\Entitlements;
use App\Entitlements\PlanEnforcement;
use App\Enums\InvoiceStatus;
use App\Enums\PaymentStatus;
use App\Enums\PlanStatus;
use App\Enums\SubscriptionStatus;
use App\Models\BillingCheckout;
use App\Models\BillingCustomer;
use App\Models\Coupon;
use App\Models\Invoice;
use App\Models\Payment;
use App\Models\Plan;
use App\Models\PlanPrice;
use App\Models\Subscription;
use App\Models\Team;
use App\Models\User;
use App\Notifications\Billing\PaymentFailedNotification;
use App\Notifications\Billing\ReceiptNotification;
use App\Notifications\Billing\SubscriptionCancelledNotification;
use App\Notifications\Billing\TrialEndingNotification;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Closure;
use DateTimeInterface;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Notifications\Notification;
use Illuminate\Support\Facades\DB;

/**
 * The one place a subscription changes state. Controllers, the admin panel,
 * gateway webhooks and the scheduler all come through here, so the lifecycle
 * is the same whichever gateway takes the money:
 *
 *     free -> trial (if the plan has one) -> active -> past due -> ended -> free
 *
 * A workspace always has exactly one live subscription. On the default plan
 * that is a row with gateway "manual"; so is a trial and a plan given by an
 * admin. Starting a paid plan ends that row and writes a new one; ending a
 * paid plan writes the default one back (AssignPlan). Entitlements read the
 * live row, so limits change in the same transaction as the subscription.
 *
 * Whenever the plan a workspace is on changes (a plan starts, is changed,
 * ends), the workspace is brought in line with it in that same transaction:
 * what it has more of than the new plan allows is paused or held, never
 * deleted, and what was waiting for room is let go. The rules are in
 * App\Entitlements\PlanEnforcement.
 *
 * A plan whose payment keeps failing stays as it is for the grace period
 * (past due) and then ENDS: the workspace is on the default plan from that
 * moment, with those same rules. There is no state in between ("restricted",
 * read-only): the free plan with its surplus paused is that state.
 *
 * Two kinds of gateway are driven from here (see Contracts\Gateway):
 * Stripe runs its subscriptions itself and reports through webhooks; for
 * CHIP this class issues the invoices and charges the saved card, from tick().
 *
 * Everything a gateway reports is applied through handle(), which is safe to
 * call twice with the same event and with events in the wrong order.
 */
class Subscriptions
{
    /** Whether the changes being made are an admin's, for the audit log. */
    private bool $asAdmin = false;

    public function __construct(
        private GatewayRegistry $gateways,
        private Invoicing $invoicing,
        private Coupons $coupons,
        private Tax $tax,
        private AssignPlan $assignPlan,
        private Entitlements $entitlements,
        private PlanEnforcement $enforcement,
    ) {}

    /*
    |--------------------------------------------------------------------------
    | Reading
    |--------------------------------------------------------------------------
    */

    /**
     * The workspace's live subscription.
     */
    public function current(Team $team): ?Subscription
    {
        return $team->subscriptions()->live()->with(['plan', 'price.plan', 'pendingPrice.plan', 'coupon'])->latest()->first();
    }

    /**
     * What the first invoice of a subscription to `$price` comes to.
     */
    public function quote(Team $team, PlanPrice $price, ?Coupon $coupon = null): Quote
    {
        return Quote::make(
            $price->currency,
            [self::planLine($price)],
            $coupon,
            $this->tax->rateFor(BillingCustomer::for($team), $price->currency),
            $price->tax_inclusive,
        );
    }

    /**
     * What moving a paid subscription to another price means: an upgrade
     * charged now, or a downgrade at the end of the period.
     *
     * A move counts as an upgrade when it goes to a higher tier, or from
     * monthly to yearly on the same plan, and something is left to pay
     * after the unused time is given back. Everything else waits for the
     * period to end, so nobody is ever owed money back.
     *
     * @throws BillingException
     */
    public function previewChange(Subscription $subscription, PlanPrice $to, ?DateTimeInterface $at = null): PlanChange
    {
        $from = $subscription->price;
        $at = CarbonImmutable::instance($at ?? now());

        if ($from === null || ! $subscription->isPaid() || $subscription->current_period_start === null || $subscription->current_period_end === null) {
            throw new BillingException('This workspace has no paid plan to change.');
        }

        if ($from->id === $to->id) {
            throw new BillingException('This workspace is already on that plan.');
        }

        if (strtoupper($from->currency) !== strtoupper($to->currency)) {
            throw new BillingException("Your plan is billed in {$from->currency}. To pay in {$to->currency}, cancel the plan and subscribe again when it ends.");
        }

        $sameInterval = $from->interval === $to->interval;
        $bigger = $to->plan->tier > $from->plan->tier
            || ($to->plan_id === $from->plan_id && $from->interval === 'month' && $to->interval === 'year');

        $proration = Proration::between($from->amount_minor, $to->amount_minor, $subscription->current_period_start, $subscription->current_period_end, $at, $sameInterval);

        if (! $bigger || $proration->due() < 0) {
            return new PlanChange(PlanChange::DOWNGRADE, $from, $to, CarbonImmutable::instance($subscription->current_period_end));
        }

        // A percentage coupon still running discounts the difference too. A
        // fixed amount is per invoice period, so it stays out of prorations.
        $coupon = $this->coupons->activeFor($subscription, $at);

        $quote = Quote::make(
            $to->currency,
            [
                ['description' => $sameInterval ? "{$to->plan->name} plan, rest of this period" : self::planLine($to)['description'], 'amount_minor' => $proration->charge],
                ['description' => "Unused time on {$from->plan->name}", 'amount_minor' => -$proration->credit],
            ],
            $coupon !== null && $coupon->isPercent() ? $coupon : null,
            $this->tax->rateFor(BillingCustomer::for($subscription->team), $to->currency),
            $to->tax_inclusive,
        );

        return new PlanChange(PlanChange::UPGRADE, $from, $to, $at, $quote, $proration);
    }

    /*
    |--------------------------------------------------------------------------
    | What a workspace owner asks for
    |--------------------------------------------------------------------------
    */

    /**
     * Start the plan's free trial. No payment method is asked for; a
     * workspace gets one trial.
     *
     * @throws BillingException
     */
    public function startTrial(Team $team, PlanPrice $price): Subscription
    {
        $this->assertSellable($price);

        $customer = BillingCustomer::for($team);
        $current = $this->current($team);

        if ($price->plan->trial_days <= 0) {
            throw new BillingException("The {$price->plan->name} plan has no free trial.");
        }

        if ($customer->trial_used_at !== null) {
            throw new BillingException('This workspace has already had its free trial.');
        }

        if ($current !== null && ($current->isPaid() || $current->status === SubscriptionStatus::Trialing)) {
            throw new BillingException('A trial can only be started from the free plan.');
        }

        return DB::transaction(function () use ($team, $price, $customer): Subscription {
            $ends = now()->addDays($price->plan->trial_days);

            $subscription = $this->replace($team, [
                'plan_id' => $price->plan_id,
                'plan_price_id' => $price->id,
                'gateway' => 'manual',
                'status' => SubscriptionStatus::Trialing,
                'trial_ends_at' => $ends,
                'current_period_start' => now(),
                'current_period_end' => $ends,
            ]);

            $customer->forceFill(['trial_used_at' => now()])->save();

            $this->audit('billing.trial.started', $subscription, ['plan' => $price->plan->key, 'ends_at' => $ends->toIso8601String()], "{$price->plan->name} trial");

            return $subscription;
        });
    }

    /**
     * Subscribe a workspace that is on the free plan or a trial.
     *
     * @param  Closure(BillingCheckout): ReturnUrls  $urls
     *
     * @throws BillingException
     */
    public function checkout(Team $team, PlanPrice $price, ?string $gateway, ?Coupon $coupon, ?User $user, Closure $urls): Outcome
    {
        $this->assertSellable($price);

        $current = $this->current($team);

        if ($current !== null && $current->isPaid()) {
            throw new BillingException('This workspace already has a paid plan. Change the plan instead.');
        }

        $gateway = $this->gateways->choose($price->currency, $gateway);
        $quote = $this->quote($team, $price, $coupon);

        // Nothing to pay and nobody else keeping the books: the plan simply starts.
        if ($quote->total === 0 && ! $gateway->drivesRenewals()) {
            $subscription = $this->activate($team, $price, $gateway->key(), $coupon, ['current_period_start' => now()]);

            $this->settleFreeInvoice($subscription, $quote, Invoice::KIND_SUBSCRIPTION);

            return Outcome::done("{$team->name} is now on {$price->plan->name}.");
        }

        $checkout = BillingCheckout::query()->create([
            'team_id' => $team->id,
            'user_id' => $user?->id,
            'gateway' => $gateway->key(),
            'kind' => BillingCheckout::KIND_SUBSCRIBE,
            'status' => BillingCheckout::PENDING,
            'plan_price_id' => $price->id,
            'coupon_id' => $coupon?->id,
            'amount_minor' => $quote->total,
            'currency' => $quote->currency,
        ]);

        $invoice = $gateway->drivesRenewals()
            ? null
            : $this->invoicing->draft($team, null, $quote, Invoice::KIND_SUBSCRIPTION, $gateway->key(), ['plan_price_id' => $price->id]);

        return $this->openPage($checkout, $invoice, fn () => $gateway->subscribePage($checkout, $price, $quote, $coupon, $urls($checkout)));
    }

    /**
     * Move a paid subscription to another price: an upgrade now, charging
     * the prorated difference, or a downgrade at the end of the period.
     *
     * @param  Closure(BillingCheckout): ReturnUrls  $urls
     *
     * @throws BillingException
     */
    public function changePlan(Subscription $subscription, PlanPrice $to, ?User $user, Closure $urls): Outcome
    {
        $this->assertSellable($to);

        if ($subscription->status !== SubscriptionStatus::Active) {
            throw new BillingException($subscription->status === SubscriptionStatus::PastDue
                ? 'Settle the open payment first, then change the plan.'
                : 'This plan cannot be changed right now.');
        }

        if ($subscription->cancel_at_period_end) {
            throw new BillingException('This plan is cancelled. Resume it first, then change it.');
        }

        $change = $this->previewChange($subscription, $to);
        $gateway = $this->gateways->get($subscription->gateway);
        $team = $subscription->team;

        if (! $change->isUpgrade()) {
            $meta = $this->atGateway(fn () => $gateway->scheduleSwap($subscription, $to));

            $subscription->forceFill([
                'pending_plan_price_id' => $to->id,
                'cancel_at_period_end' => false,
                'meta' => [...($subscription->meta ?? []), ...$meta],
            ])->save();

            $this->audit('billing.subscription.downgrade_scheduled', $subscription, [
                'from' => $change->from->plan->key, 'to' => $to->plan->key, 'interval' => $to->interval, 'at' => $change->effectiveAt->toIso8601String(),
            ], "{$change->from->plan->name} to {$to->plan->name}");

            return Outcome::done("{$team->name} moves to {$to->plan->name} on {$change->effectiveAt->format('j F Y')}.");
        }

        if ($subscription->pending_plan_price_id !== null) {
            $this->cancelPendingChange($subscription);
        }

        $quote = $change->quote ?? throw new BillingException('This plan cannot be changed right now.');

        if ($gateway->drivesRenewals()) {
            // The gateway invoices and charges the difference, or changes nothing.
            $this->atGateway(fn () => $gateway->swap($subscription, $to, $change->effectiveAt));
            $this->applyChange($subscription, $to, $change->effectiveAt);

            return Outcome::done("{$team->name} is now on {$to->plan->name}.");
        }

        if ($quote->total === 0) {
            $this->applyChange($subscription, $to, $change->effectiveAt);

            return Outcome::done("{$team->name} is now on {$to->plan->name}.");
        }

        $invoice = $this->invoicing->draft($team, $subscription, $quote, Invoice::KIND_PRORATION, $gateway->key(), [
            'plan_price_id' => $to->id,
            'period_start' => $change->effectiveAt,
            'period_end' => $change->proration?->restartsPeriod ? self::periodEnd($change->effectiveAt, $to->interval) : $subscription->current_period_end,
        ]);

        $customer = BillingCustomer::for($team);

        // No saved card (the last payment was FPX or an e-wallet): pay on the hosted page.
        if (! $customer->hasPaymentMethod($gateway->key())) {
            $checkout = BillingCheckout::query()->create([
                'team_id' => $team->id,
                'user_id' => $user?->id,
                'gateway' => $gateway->key(),
                'kind' => BillingCheckout::KIND_CHANGE,
                'status' => BillingCheckout::PENDING,
                'plan_price_id' => $to->id,
                'amount_minor' => $quote->total,
                'currency' => $quote->currency,
            ]);

            return $this->openPage($checkout, $invoice, fn () => $gateway->invoicePage($checkout, $invoice, $urls($checkout)));
        }

        $this->invoicing->issue($invoice);
        $result = $this->charge($invoice, $customer);

        if ($result->succeeded()) {
            return Outcome::done("{$team->name} is now on {$to->plan->name}.");
        }

        if ($result->failed()) {
            $this->invoicing->close($invoice);

            throw new BillingException('Your saved card was declined, so the plan was not changed. Update your payment method and try again.');
        }

        return Outcome::done('The payment is being confirmed. The plan changes as soon as it is.');
    }

    /**
     * Call off a downgrade that is waiting for the period to end.
     *
     * @throws BillingException
     */
    public function cancelPendingChange(Subscription $subscription): void
    {
        if ($subscription->pending_plan_price_id === null) {
            return;
        }

        $meta = $this->atGateway(fn () => $this->gatewayOf($subscription)?->scheduleSwap($subscription, null) ?? []);

        $subscription->forceFill([
            'pending_plan_price_id' => null,
            'meta' => [...($subscription->meta ?? []), ...$meta],
        ])->save();

        $this->audit('billing.subscription.downgrade_canceled', $subscription, [], $subscription->plan->name);
    }

    /**
     * Cancel: the plan stays until the paid period ends, and can be resumed
     * until then. A trial, or a plan that is past due, ends at once.
     *
     * @throws BillingException
     */
    public function cancel(Subscription $subscription, ?string $reason = null, bool $atPeriodEnd = true): void
    {
        if (! $subscription->status->isLive()) {
            return;
        }

        if (! $subscription->isPaid() && $subscription->plan->is_default) {
            throw new BillingException('This workspace is on the free plan: there is nothing to cancel.');
        }

        $reason = $reason === null ? null : mb_substr(trim($reason), 0, 500);
        $immediately = ! $atPeriodEnd
            || ! $subscription->isPaid()
            || $subscription->status === SubscriptionStatus::PastDue
            || $subscription->current_period_end === null
            || $subscription->current_period_end->isPast();

        if ($subscription->pending_plan_price_id !== null) {
            $this->cancelPendingChange($subscription);
        }

        if ($subscription->isPaid()) {
            $this->atGateway(fn () => $this->gatewayOf($subscription)?->cancel($subscription, ! $immediately));
        }

        if ($immediately) {
            $subscription->forceFill(['cancel_reason' => $reason])->save();
            $this->end($subscription, SubscriptionStatus::Canceled, SubscriptionCancelledNotification::ENDED);

            return;
        }

        if ($subscription->cancel_at_period_end) {
            return;
        }

        $subscription->forceFill([
            'cancel_at_period_end' => true,
            'canceled_at' => now(),
            'cancel_reason' => $reason,
        ])->save();

        $this->audit('billing.subscription.canceled', $subscription, ['at_period_end' => true, 'ends_at' => $subscription->current_period_end->toIso8601String(), 'reason' => $reason], $subscription->plan->name);
        $this->notify($subscription->team, new SubscriptionCancelledNotification($subscription, SubscriptionCancelledNotification::SCHEDULED));
    }

    /**
     * Undo a cancellation that has not taken effect yet.
     *
     * @throws BillingException
     */
    public function resume(Subscription $subscription): void
    {
        if (! $subscription->status->isLive() || ! $subscription->cancel_at_period_end) {
            throw new BillingException('There is no cancellation to undo.');
        }

        $this->atGateway(fn () => $this->gatewayOf($subscription)?->resume($subscription));

        $subscription->forceFill(['cancel_at_period_end' => false, 'canceled_at' => null, 'cancel_reason' => null])->save();

        $this->audit('billing.subscription.resumed', $subscription, [], $subscription->plan->name);
    }

    /**
     * Put a coupon on a running paid subscription. It discounts from the
     * next invoice on.
     *
     * @throws BillingException
     */
    public function applyCoupon(Subscription $subscription, string $code): Coupon
    {
        $price = $subscription->price;

        if (! $subscription->isPaid() || $price === null || ! $subscription->status->isLive()) {
            throw new BillingException('Enter the coupon when you subscribe: it is applied at checkout.', 'coupon');
        }

        if ($this->coupons->activeFor($subscription) !== null) {
            throw new BillingException('A coupon is already applied to this plan.', 'coupon');
        }

        $coupon = $this->coupons->resolve($code, $subscription->team, $price);

        $this->atGateway(fn () => $this->gatewayOf($subscription)?->applyCoupon($subscription, $coupon));

        if (! $this->coupons->redeem($coupon, $subscription->team, $subscription)) {
            throw new BillingException('This coupon has been used as many times as it allows.', 'coupon');
        }

        // It starts with the next invoice, so its months are counted from there.
        $subscription->forceFill([
            'coupon_id' => $coupon->id,
            'coupon_ends_at' => $this->coupons->endsAt($coupon, $subscription->current_period_end ?? now()),
        ])->save();

        $this->audit('billing.coupon.applied', $subscription, ['coupon' => $coupon->code], $coupon->code);

        return $coupon;
    }

    /**
     * Send the owner to pay the invoice a past-due plan is waiting for.
     *
     * @param  Closure(BillingCheckout): ReturnUrls  $urls
     *
     * @throws BillingException
     */
    public function payOpenInvoice(Subscription $subscription, ?User $user, Closure $urls): Outcome
    {
        $invoice = $this->openInvoice($subscription);
        $gateway = $this->gatewayOf($subscription);

        if ($invoice === null || $gateway === null) {
            throw new BillingException('There is nothing to pay right now.');
        }

        $checkout = BillingCheckout::query()->make([
            'team_id' => $subscription->team_id,
            'user_id' => $user?->id,
            'gateway' => $gateway->key(),
            'kind' => BillingCheckout::KIND_INVOICE,
            'status' => BillingCheckout::PENDING,
            'amount_minor' => $invoice->total_minor,
            'currency' => $invoice->currency,
        ]);

        return $this->openPage($checkout, $invoice, fn () => $gateway->invoicePage($checkout, $invoice, $urls($checkout)));
    }

    /**
     * Send the owner to save a new payment method.
     *
     * @param  Closure(BillingCheckout): ReturnUrls  $urls
     *
     * @throws BillingException
     */
    public function updatePaymentMethod(Team $team, ?User $user, Closure $urls): Outcome
    {
        $subscription = $this->current($team);
        $gateway = $subscription !== null && $subscription->isPaid()
            ? $this->gatewayOf($subscription)
            : (($saved = BillingCustomer::for($team)->pm_gateway) !== null && $this->gateways->has($saved) ? $this->gateways->get($saved) : null);

        if ($gateway === null || ! $gateway->isConfigured()) {
            throw new BillingException('A payment method is saved when you subscribe to a plan.');
        }

        $checkout = BillingCheckout::query()->make([
            'team_id' => $team->id,
            'user_id' => $user?->id,
            'gateway' => $gateway->key(),
            'kind' => BillingCheckout::KIND_PAYMENT_METHOD,
            'status' => BillingCheckout::PENDING,
            'amount_minor' => 0,
            'currency' => $subscription?->price->currency ?? 'MYR',
        ]);

        return $this->openPage($checkout, null, fn () => $gateway->paymentMethodPage($checkout, $urls($checkout)));
    }

    /*
    |--------------------------------------------------------------------------
    | What an admin does
    |--------------------------------------------------------------------------
    */

    /**
     * Run a callback as a superadmin: what it changes is audited as theirs.
     *
     * @template T
     *
     * @param  Closure(self): T  $callback
     * @return T
     */
    public function asAdmin(Closure $callback): mixed
    {
        $before = $this->asAdmin;
        $this->asAdmin = true;

        try {
            return $callback($this);
        } finally {
            $this->asAdmin = $before;
        }
    }

    /**
     * Give a workspace a plan without charging for it, optionally until a
     * date. A paid plan it had is cancelled at its gateway first.
     *
     * @throws BillingException
     */
    public function grant(Team $team, Plan $plan, ?DateTimeInterface $until = null, ?string $note = null): Subscription
    {
        $current = $this->current($team);

        $this->stopCharging($team);

        return DB::transaction(function () use ($team, $plan, $until, $note, $current): Subscription {
            $subscription = $this->replace($team, [
                'plan_id' => $plan->id,
                'gateway' => 'manual',
                'status' => SubscriptionStatus::Active,
                'current_period_start' => now(),
                'current_period_end' => $until,
                'meta' => ['comped' => true, 'note' => $note],
            ]);

            $this->audit('billing.subscription.granted', $subscription, [
                'from' => $current?->plan->key, 'to' => $plan->key, 'until' => $until?->format(DATE_ATOM), 'note' => $note,
            ], "{$team->name}: {$plan->name}".($until === null ? '' : ' until '.$until->format('j M Y')));

            return $subscription;
        });
    }

    /**
     * Cancel the workspace's paid subscription at its gateway, right now,
     * so nothing more is charged. The subscription row is left to whoever
     * replaces it (grant(), AssignPlan).
     *
     * @throws BillingException
     */
    public function stopCharging(Team $team): void
    {
        $current = $this->current($team);

        if ($current === null || ! $current->isPaid()) {
            return;
        }

        if ($current->pending_plan_price_id !== null) {
            $this->cancelPendingChange($current);
        }

        $this->atGateway(fn () => $this->gatewayOf($current)?->cancel($current, false));

        $this->audit('billing.subscription.stopped_at_gateway', $current, ['gateway' => $current->gateway], $current->plan->name);
    }

    /**
     * Refund a payment, in full or in part.
     *
     * @throws BillingException
     */
    public function refund(Payment $payment, int $amountMinor, ?string $reason = null): Payment
    {
        if ($amountMinor <= 0 || $amountMinor > $payment->refundableMinor()) {
            throw new BillingException('At most '.Money::format($payment->refundableMinor(), $payment->currency).' of this payment can be refunded.', 'amount');
        }

        $total = $this->gateways->has($payment->gateway)
            ? (int) $this->atGateway(fn () => $this->gateways->get($payment->gateway)->refund($payment, $amountMinor))
            : $payment->refunded_minor + $amountMinor;

        $this->applyRefund($payment, $total);

        $this->audit('billing.payment.refunded', $payment, [
            'amount_minor' => $amountMinor, 'currency' => $payment->currency, 'reason' => $reason,
        ], Money::format($amountMinor, $payment->currency).' refunded', $payment->team);

        return $payment;
    }

    /**
     * Record that an open invoice was paid outside the gateway (a bank
     * transfer), and let the subscription carry on as if it had been charged.
     *
     * @throws BillingException
     */
    public function markInvoicePaid(Invoice $invoice, string $reason): Invoice
    {
        if ($invoice->status !== InvoiceStatus::Open) {
            throw new BillingException('Only an open invoice can be marked as paid.');
        }

        if ($this->gateways->has($invoice->gateway) && $this->gateways->get($invoice->gateway)->drivesRenewals()) {
            throw new BillingException('This invoice belongs to '.ucfirst($invoice->gateway).'. Mark it as paid there; Zenister follows.');
        }

        DB::transaction(function () use ($invoice): void {
            Payment::query()->create([
                'team_id' => $invoice->team_id,
                'invoice_id' => $invoice->id,
                'gateway' => 'manual',
                'gateway_payment_id' => "manual:{$invoice->id}",
                'method' => 'manual',
                'status' => PaymentStatus::Succeeded,
                'amount_minor' => $invoice->total_minor,
                'currency' => $invoice->currency,
                'paid_at' => now(),
            ]);

            if ($this->invoicing->markPaid($invoice)) {
                $this->afterOwnInvoicePaid($invoice, null, now());
            }
        });

        $this->audit('billing.invoice.marked_paid', $invoice, ['reason' => $reason, 'total_minor' => $invoice->total_minor], (string) $invoice->number, $invoice->team);

        return $invoice;
    }

    /*
    |--------------------------------------------------------------------------
    | What a gateway reports
    |--------------------------------------------------------------------------
    */

    /**
     * Apply one gateway event. Returns false when there was nothing to do
     * with it: unknown to us, already applied, or older than what we know.
     *
     * @throws GatewayException when the gateway has to be asked and cannot be reached.
     */
    public function handle(GatewayEvent $event): bool
    {
        return match ($event->kind) {
            GatewayEvent::PAYMENT_SUCCEEDED => $this->recordPayment($event),
            GatewayEvent::PAYMENT_FAILED => $this->recordFailedPayment($event),
            GatewayEvent::SUBSCRIPTION_SYNCED => $this->sync($event),
            GatewayEvent::SUBSCRIPTION_ENDED => $this->gatewayEnded($event),
            GatewayEvent::CHECKOUT_COMPLETED => $this->checkoutCompleted($event),
            GatewayEvent::METHOD_SAVED => $this->methodSaved($event),
            GatewayEvent::REFUNDED => $this->refunded($event),
            default => false,
        };
    }

    /**
     * Ask the gateway what became of a hosted page visit and apply it. Used
     * when the customer comes back, in case they are faster than the webhook.
     */
    public function settle(BillingCheckout $checkout): void
    {
        if (! $checkout->isPending() || ! $this->gateways->has($checkout->gateway)) {
            return;
        }

        try {
            foreach ($this->gateways->get($checkout->gateway)->checkoutEvents($checkout) as $event) {
                $this->handle($event);
            }
        } catch (GatewayException) {
            // The webhook will bring the same news.
        }
    }

    /*
    |--------------------------------------------------------------------------
    | The clock
    |--------------------------------------------------------------------------
    */

    /**
     * Everything that happens because time passed. Run by `billing:run`
     * every few minutes; safe to run at any time, any number of times.
     *
     * @return array<string, int>
     */
    public function tick(): array
    {
        $done = ['trial_reminders' => 0, 'ended' => 0, 'renewed' => 0, 'past_due' => 0, 'retried' => 0, 'checkouts_closed' => 0];
        $now = CarbonImmutable::instance(now());

        // Trials about to end: one reminder.
        Subscription::query()->live()
            ->where('status', SubscriptionStatus::Trialing->value)
            ->whereNull('trial_reminded_at')
            ->where('trial_ends_at', '>', $now)
            ->where('trial_ends_at', '<=', $now->addDays((int) config('billing.trial.reminder_days', 3)))
            ->get()
            ->each(function (Subscription $subscription) use (&$done): void {
                $subscription->forceFill(['trial_reminded_at' => now()])->save();
                $this->notify($subscription->team, new TrialEndingNotification($subscription));
                $done['trial_reminders']++;
            });

        // Trials and plans given until a date that are over.
        Subscription::query()->live()
            ->where('gateway', 'manual')
            ->whereNotNull('current_period_end')
            ->where('current_period_end', '<=', $now)
            ->get()
            ->each(function (Subscription $subscription) use (&$done): void {
                $trial = $subscription->status === SubscriptionStatus::Trialing;
                $this->end($subscription, SubscriptionStatus::Expired, $trial ? SubscriptionCancelledNotification::TRIAL_ENDED : SubscriptionCancelledNotification::ENDED);
                $done['ended']++;
            });

        $selfDriven = $this->selfDrivenGateways();

        // Periods that ended on a gateway that leaves renewals to us.
        Subscription::query()->live()
            ->whereIn('gateway', $selfDriven)
            ->where('status', SubscriptionStatus::Active->value)
            ->where('current_period_end', '<=', $now)
            ->whereDoesntHave('invoices', fn ($query) => $query->where('kind', Invoice::KIND_RENEWAL)->where('status', InvoiceStatus::Open->value))
            ->orderBy('current_period_end')
            ->get()
            ->each(function (Subscription $subscription) use (&$done): void {
                $outcome = $this->renew($subscription);
                $done[$outcome] = ($done[$outcome] ?? 0) + 1;
            });

        // A renewal charge that never got an answer counts as failed after an hour.
        Subscription::query()->live()
            ->whereIn('gateway', $selfDriven)
            ->where('status', SubscriptionStatus::Active->value)
            ->whereHas('invoices', fn ($query) => $query->where('kind', Invoice::KIND_RENEWAL)->where('status', InvoiceStatus::Open->value)->where('issued_at', '<=', $now->subHour()))
            ->get()
            ->each(function (Subscription $subscription) use (&$done): void {
                $this->markPastDue($subscription, $this->openInvoice($subscription));
                $done['past_due']++;
            });

        // Dunning: the next retry of a failed payment.
        Subscription::query()->live()
            ->where('status', SubscriptionStatus::PastDue->value)
            ->whereNotNull('next_dunning_at')
            ->where('next_dunning_at', '<=', $now)
            ->where(fn ($query) => $query->whereNull('grace_ends_at')->orWhere('grace_ends_at', '>', $now))
            ->get()
            ->each(function (Subscription $subscription) use (&$done): void {
                $this->retry($subscription);
                $done['retried']++;
            });

        // The grace period is over: the plan ends.
        Subscription::query()->live()
            ->where('status', SubscriptionStatus::PastDue->value)
            ->where('grace_ends_at', '<=', $now)
            ->get()
            ->each(function (Subscription $subscription) use (&$done): void {
                try {
                    $this->gatewayOf($subscription)?->cancel($subscription, false);
                } catch (GatewayException $e) {
                    report($e);
                }

                $this->end($subscription, SubscriptionStatus::Expired, SubscriptionCancelledNotification::UNPAID);
                $done['ended']++;
            });

        // A cancelled plan whose gateway never said it ended (a lost webhook).
        Subscription::query()->live()
            ->whereNotIn('gateway', ['manual', ...$selfDriven])
            ->where('cancel_at_period_end', true)
            ->where('current_period_end', '<=', $now->subDay())
            ->get()
            ->each(function (Subscription $subscription) use (&$done): void {
                $this->end($subscription, SubscriptionStatus::Canceled, SubscriptionCancelledNotification::ENDED);
                $done['ended']++;
            });

        // A workspace that was deleted stops paying.
        Subscription::query()->live()
            ->where('gateway', '!=', 'manual')
            ->whereHas('team', fn ($query) => $query->onlyTrashed())
            ->get()
            ->each(function (Subscription $subscription) use (&$done): void {
                try {
                    $this->cancel($subscription, 'Workspace deleted', false);
                    $done['ended']++;
                } catch (BillingException $e) {
                    report($e);
                }
            });

        // Hosted pages nobody finished.
        BillingCheckout::query()
            ->where('status', BillingCheckout::PENDING)
            ->where('created_at', '<=', $now->subHours((int) config('billing.checkout_ttl_hours', 24)))
            ->get()
            ->each(function (BillingCheckout $checkout) use (&$done): void {
                $this->settle($checkout);

                if ($checkout->refresh()->isPending()) {
                    $this->closeCheckout($checkout, BillingCheckout::EXPIRED);
                    $done['checkouts_closed']++;
                }
            });

        return $done;
    }

    /*
    |--------------------------------------------------------------------------
    | Renewals and dunning
    |--------------------------------------------------------------------------
    */

    /**
     * The period of a self-driven subscription is over: end it if it was
     * cancelled, otherwise invoice the next period and charge the saved card.
     * Returns "renewed", "past_due" or "ended".
     */
    private function renew(Subscription $subscription): string
    {
        if ($subscription->cancel_at_period_end) {
            $this->end($subscription, SubscriptionStatus::Canceled, SubscriptionCancelledNotification::ENDED);

            return 'ended';
        }

        $start = CarbonImmutable::instance($subscription->current_period_end ?? now());

        // A downgrade that was waiting for this moment.
        if ($subscription->pending_plan_price_id !== null && ($pending = $subscription->pendingPrice) !== null) {
            $this->applyChange($subscription, $pending, $start, restartPeriod: false);
        }

        $price = $subscription->price;

        if ($price === null) {
            $this->end($subscription, SubscriptionStatus::Expired, SubscriptionCancelledNotification::ENDED);

            return 'ended';
        }

        $team = $subscription->team;
        $customer = BillingCustomer::for($team);
        $coupon = $this->coupons->activeFor($subscription, $start);
        $quote = Quote::make($price->currency, [self::planLine($price)], $coupon, $this->tax->rateFor($customer, $price->currency), $price->tax_inclusive);

        $invoice = DB::transaction(function () use ($subscription, $team, $quote, $price, $start, $coupon): Invoice {
            $invoice = $this->invoicing->issue($this->invoicing->draft($team, $subscription, $quote, Invoice::KIND_RENEWAL, $subscription->gateway, [
                'plan_price_id' => $price->id,
                'period_start' => $start,
                'period_end' => self::periodEnd($start, $price->interval),
            ]));

            // A one-time coupon has now been used.
            if ($coupon !== null && $coupon->duration === Coupon::ONCE) {
                $subscription->forceFill(['coupon_id' => null, 'coupon_ends_at' => null])->save();
            }

            return $invoice;
        });

        if ($quote->total === 0) {
            if ($this->invoicing->markPaid($invoice)) {
                $this->afterOwnInvoicePaid($invoice, null, now());
            }

            return 'renewed';
        }

        try {
            $result = $this->charge($invoice, $customer);
        } catch (GatewayException $e) {
            // The gateway is down, not the card: the invoice stays open and is looked at again.
            report($e);

            return 'renewed';
        }

        if ($result->failed()) {
            $this->markPastDue($subscription, $invoice);

            return 'past_due';
        }

        return 'renewed';
    }

    /**
     * One dunning step: try the open invoice again, and tell the owner when
     * that fails too.
     */
    private function retry(Subscription $subscription): void
    {
        $invoice = $this->openInvoice($subscription);
        $customer = BillingCustomer::for($subscription->team);

        if ($invoice !== null && $customer->hasPaymentMethod($subscription->gateway)) {
            try {
                if ($this->charge($invoice, $customer)->succeeded()) {
                    return;
                }
            } catch (GatewayException $e) {
                report($e);
            }
        }

        $step = $subscription->dunning_step + 1;
        $days = array_values((array) config('billing.dunning.retry_days', []));
        $since = CarbonImmutable::instance($subscription->past_due_since ?? now());

        $subscription->refresh()->forceFill([
            'dunning_step' => $step,
            'next_dunning_at' => isset($days[$step]) ? $since->addDays((int) $days[$step]) : null,
        ])->save();

        $this->notify($subscription->team, new PaymentFailedNotification($subscription, $invoice, $step));
    }

    /**
     * A renewal could not be paid: the plan stays for a grace period while
     * the payment is retried.
     */
    private function markPastDue(Subscription $subscription, ?Invoice $invoice = null): void
    {
        if ($subscription->status === SubscriptionStatus::PastDue || ! $subscription->status->isLive()) {
            return;
        }

        $days = array_values((array) config('billing.dunning.retry_days', []));

        $subscription->forceFill([
            'status' => SubscriptionStatus::PastDue,
            'past_due_since' => now(),
            'dunning_step' => 0,
            'next_dunning_at' => isset($days[0]) ? now()->addDays((int) $days[0]) : null,
            'grace_ends_at' => now()->addDays((int) config('billing.dunning.grace_days', 7)),
        ])->save();

        $this->audit('billing.subscription.past_due', $subscription, ['invoice' => $invoice?->number, 'grace_ends_at' => $subscription->grace_ends_at?->toIso8601String()], $subscription->plan->name);
        $this->notify($subscription->team, new PaymentFailedNotification($subscription, $invoice, 0));
    }

    /**
     * The open payment went through: back to active.
     */
    private function recover(Subscription $subscription): void
    {
        if ($subscription->status !== SubscriptionStatus::PastDue) {
            return;
        }

        $subscription->forceFill([
            'status' => SubscriptionStatus::Active,
            'past_due_since' => null,
            'dunning_step' => 0,
            'next_dunning_at' => null,
            'grace_ends_at' => null,
        ])->save();

        $this->audit('billing.subscription.recovered', $subscription, [], $subscription->plan->name);
    }

    /**
     * Charge an issued invoice to the saved payment method and record the
     * attempt. A success is applied before this returns.
     *
     * @throws GatewayException
     */
    private function charge(Invoice $invoice, BillingCustomer $customer): ChargeResult
    {
        $result = $this->gateways->get($invoice->gateway)->chargeInvoice($invoice, $customer);

        // Keep the attempt first, so whatever is said about it, now or by a
        // late webhook, finds its invoice.
        if ($result->paymentId !== null) {
            Payment::query()->firstOrCreate(
                ['gateway' => $invoice->gateway, 'gateway_payment_id' => $result->paymentId],
                [
                    'team_id' => $invoice->team_id,
                    'invoice_id' => $invoice->id,
                    'status' => $result->failed() ? PaymentStatus::Failed : PaymentStatus::Pending,
                    'amount_minor' => $invoice->total_minor,
                    'currency' => $invoice->currency,
                    'failure_code' => $result->failureCode,
                    'failure_message' => $result->failureMessage === null ? null : mb_substr($result->failureMessage, 0, 500),
                ],
            );
        }

        if ($result->succeeded() && $result->event !== null) {
            $this->handle($result->event);
        }

        return $result;
    }

    /*
    |--------------------------------------------------------------------------
    | Gateway events
    |--------------------------------------------------------------------------
    */

    private function recordPayment(GatewayEvent $event): bool
    {
        $paymentId = $event->string('payment_id');

        if ($paymentId === null) {
            return false;
        }

        $receipt = DB::transaction(function () use ($event, $paymentId): Invoice|bool {
            $payment = Payment::query()->where(['gateway' => $event->gateway, 'gateway_payment_id' => $paymentId])->lockForUpdate()->first();

            if ($payment !== null && $payment->status->wasPaid()) {
                return false;
            }

            $checkout = $this->checkoutFor($event);
            $team = $payment->team ?? $checkout->team ?? $this->teamFor($event);

            if ($team === null) {
                return false;
            }

            $customer = BillingCustomer::for($team);
            $paidAt = CarbonImmutable::createFromTimestamp($event->int('paid_at') ?? $event->occurredAt);
            $gatewayInvoice = $event->data['invoice'] ?? null;
            $subscription = null;

            if (is_array($gatewayInvoice) && filled($gatewayInvoice['id'] ?? null)) {
                $subscription = $this->gatewaySubscription($event);
                $invoice = $this->invoicing->mirror($team, $subscription, $event->gateway, (string) $event->string('currency'), $gatewayInvoice, $paidAt);
            } else {
                $invoice = $payment->invoice ?? $checkout?->invoice;
            }

            $amount = $event->int('amount_minor') ?? 0;

            if ($amount > 0 || $payment !== null) {
                $payment ??= new Payment(['gateway' => $event->gateway, 'gateway_payment_id' => $paymentId]);
                $payment->forceFill([
                    'team_id' => $team->id,
                    'invoice_id' => $invoice?->id,
                    'method' => $event->data['method']['type'] ?? $payment->method,
                    'status' => PaymentStatus::Succeeded,
                    'amount_minor' => $amount,
                    'currency' => $event->string('currency') ?? $invoice->currency ?? 'MYR',
                    'failure_code' => null,
                    'failure_message' => null,
                    'paid_at' => $paidAt,
                    'raw' => (array) ($event->data['refs'] ?? []) ?: $payment->raw,
                ])->save();
            }

            $this->saveMethod($customer, $event);

            if ($checkout !== null && $checkout->isPending()) {
                $checkout->forceFill(['status' => BillingCheckout::COMPLETED, 'completed_at' => now()])->save();
            }

            if ($invoice === null) {
                return true;
            }

            if (! $this->invoicing->markPaid($invoice, $paidAt)) {
                return true;
            }

            if ($this->gateways->get($event->gateway)->drivesRenewals()) {
                $this->afterGatewayInvoicePaid($invoice, $subscription);
            } else {
                $this->afterOwnInvoicePaid($invoice, $checkout, $paidAt);
            }

            return $invoice;
        });

        if ($receipt instanceof Invoice && $receipt->total_minor > 0 && $receipt->team !== null) {
            $this->notify($receipt->team, new ReceiptNotification($receipt));
        }

        return $receipt !== false;
    }

    /**
     * An invoice Zenister issued was paid: do what it was for.
     */
    private function afterOwnInvoicePaid(Invoice $invoice, ?BillingCheckout $checkout, DateTimeInterface $paidAt): void
    {
        $team = $invoice->team;
        $subscription = $invoice->subscription;
        $price = $invoice->plan_price_id === null ? null : PlanPrice::query()->with('plan')->find($invoice->plan_price_id);

        if ($team === null) {
            return;
        }

        if ($invoice->kind === Invoice::KIND_SUBSCRIPTION && $subscription === null && $price !== null) {
            $start = CarbonImmutable::instance($paidAt);

            $subscription = $this->activate($team, $price, $invoice->gateway, $checkout?->coupon, ['current_period_start' => $start]);

            $invoice->forceFill([
                'subscription_id' => $subscription->id,
                'period_start' => $start,
                'period_end' => $subscription->current_period_end,
            ])->save();

            return;
        }

        if ($subscription === null || ! $subscription->status->isLive()) {
            return;
        }

        if ($invoice->kind === Invoice::KIND_PRORATION && $price !== null) {
            $this->applyChange($subscription, $price, $invoice->period_start ?? $paidAt);

            return;
        }

        if ($invoice->kind === Invoice::KIND_RENEWAL) {
            $subscription->forceFill([
                'current_period_start' => $invoice->period_start ?? $subscription->current_period_end,
                'current_period_end' => $invoice->period_end ?? $subscription->current_period_end,
            ])->save();

            $this->recover($subscription);
        }
    }

    /**
     * An invoice the gateway issued was paid. The gateway moves the period
     * itself; here the plan only comes back from past due.
     */
    private function afterGatewayInvoicePaid(Invoice $invoice, ?Subscription $subscription): void
    {
        if ($subscription === null || ! $subscription->status->isLive()) {
            return;
        }

        // The subscription event may be late or lost: do not leave a paid period looking unpaid.
        if ($invoice->kind === Invoice::KIND_RENEWAL && $invoice->period_end !== null
            && ($subscription->current_period_end === null || $invoice->period_end->greaterThan($subscription->current_period_end))) {
            $subscription->forceFill(['current_period_start' => $invoice->period_start, 'current_period_end' => $invoice->period_end])->save();
        }

        if ($subscription->coupon_id !== null && $subscription->coupon?->duration === Coupon::ONCE && $invoice->discount_minor > 0) {
            $subscription->forceFill(['coupon_id' => null, 'coupon_ends_at' => null])->save();
        }

        $this->recover($subscription);
    }

    private function recordFailedPayment(GatewayEvent $event): bool
    {
        $paymentId = $event->string('payment_id');

        if ($paymentId === null) {
            return false;
        }

        return DB::transaction(function () use ($event, $paymentId): bool {
            $payment = Payment::query()->where(['gateway' => $event->gateway, 'gateway_payment_id' => $paymentId])->lockForUpdate()->first();

            // Old news: this payment went through in the meantime.
            if ($payment !== null && $payment->status->wasPaid()) {
                return false;
            }

            $checkout = $this->checkoutFor($event);
            $team = $payment->team ?? $checkout->team ?? $this->teamFor($event);

            if ($team === null) {
                return false;
            }

            $gatewayInvoice = $event->data['invoice'] ?? null;

            if (is_array($gatewayInvoice) && filled($gatewayInvoice['id'] ?? null)) {
                $invoice = $this->invoicing->mirror($team, $this->gatewaySubscription($event), $event->gateway, (string) $event->string('currency'), $gatewayInvoice);
            } else {
                $invoice = $payment->invoice ?? $checkout?->invoice;
            }

            if ($invoice !== null && $invoice->isPaid()) {
                return false;
            }

            $payment ??= new Payment(['gateway' => $event->gateway, 'gateway_payment_id' => $paymentId]);
            $payment->forceFill([
                'team_id' => $team->id,
                'invoice_id' => $invoice?->id,
                'method' => $event->data['method']['type'] ?? $payment->method,
                'status' => PaymentStatus::Failed,
                'amount_minor' => $event->int('amount_minor') ?? $invoice->total_minor ?? 0,
                'currency' => $event->string('currency') ?? $invoice->currency ?? 'MYR',
                'failure_code' => $event->string('failure_code'),
                'failure_message' => $event->string('failure_message') === null ? null : mb_substr((string) $event->string('failure_message'), 0, 500),
                'raw' => (array) ($event->data['refs'] ?? []) ?: $payment->raw,
            ])->save();

            // Only a renewal that fails puts a plan past due. A first payment
            // or an upgrade that fails changes nothing: the customer is still
            // on the hosted page and can try again.
            $subscription = $invoice?->subscription;

            if ($invoice !== null && $invoice->kind === Invoice::KIND_RENEWAL && $subscription !== null && $subscription->status === SubscriptionStatus::Active) {
                $this->markPastDue($subscription, $invoice);
            }

            return true;
        });
    }

    /**
     * A gateway that runs subscriptions tells us where one stands.
     */
    private function sync(GatewayEvent $event): bool
    {
        $reference = $event->string('subscription_ref');

        if ($reference === null) {
            return false;
        }

        return DB::transaction(function () use ($event, $reference): bool {
            $subscription = Subscription::query()->where(['gateway' => $event->gateway, 'gateway_subscription_id' => $reference])->lockForUpdate()->first();
            $status = $event->string('status');
            $at = CarbonImmutable::createFromTimestamp($event->occurredAt);
            $period = [
                'current_period_start' => self::time($event->data['period_start'] ?? null),
                'current_period_end' => self::time($event->data['period_end'] ?? null),
            ];

            if ($subscription === null) {
                // Not paid for yet: there is nothing to give the workspace.
                if ($status === 'incomplete') {
                    return false;
                }

                $team = ctype_digit((string) $event->string('team_id')) ? Team::query()->find((int) $event->string('team_id')) : null;
                $price = $event->string('plan_price_id') === null ? null : PlanPrice::query()->with('plan')->find($event->string('plan_price_id'));

                // A subscription of something else on the same gateway account.
                if ($team === null || $price === null) {
                    return false;
                }

                $checkout = $event->string('checkout_id') === null
                    ? null
                    : BillingCheckout::query()->where('team_id', $team->id)->find($event->string('checkout_id'));

                $subscription = $this->activate($team, $price, $event->gateway, $checkout?->coupon, [
                    'gateway_subscription_id' => $reference,
                    'gateway_synced_at' => $at,
                    'cancel_at_period_end' => (bool) ($event->data['cancel_at_period_end'] ?? false),
                    ...array_filter($period),
                ]);

                if ($checkout !== null && $checkout->isPending()) {
                    $checkout->forceFill(['status' => BillingCheckout::COMPLETED, 'completed_at' => now()])->save();
                }

                $this->linkCustomer($team, $event);
            } else {
                // An ended subscription stays ended, and older news never overwrites newer.
                if (! $subscription->status->isLive()) {
                    return false;
                }

                if ($subscription->gateway_synced_at !== null && $event->occurredAt < $subscription->gateway_synced_at->getTimestamp()) {
                    return false;
                }

                $cancelling = (bool) ($event->data['cancel_at_period_end'] ?? false);
                $priceId = $event->string('plan_price_id');
                $price = $priceId === null || $priceId === $subscription->plan_price_id ? null : PlanPrice::query()->find($priceId);

                $subscription->forceFill([
                    ...array_filter($period),
                    'gateway_synced_at' => $at,
                    'cancel_at_period_end' => $cancelling,
                    'canceled_at' => $cancelling ? ($subscription->canceled_at ?? now()) : null,
                ]);

                if ($price !== null) {
                    // The gateway moved the subscription: a scheduled downgrade took effect.
                    $subscription->forceFill(['plan_id' => $price->plan_id, 'plan_price_id' => $price->id, 'pending_plan_price_id' => null]);
                }

                $subscription->save();

                if ($price !== null) {
                    $subscription->unsetRelation('price')->unsetRelation('plan');
                    $this->entitlements->forget($subscription->team_id);
                    $this->enforcement->apply($subscription->team);
                }

                $this->linkCustomer($subscription->team, $event);
            }

            if ($status === 'past_due') {
                $this->markPastDue($subscription, $this->openInvoice($subscription));
            } elseif ($status === 'active') {
                $this->recover($subscription);
            }

            return true;
        });
    }

    private function gatewayEnded(GatewayEvent $event): bool
    {
        $subscription = Subscription::query()->where(['gateway' => $event->gateway, 'gateway_subscription_id' => (string) $event->string('subscription_ref')])->first();

        if ($subscription === null || ! $subscription->status->isLive()) {
            return false;
        }

        $unpaid = $subscription->status === SubscriptionStatus::PastDue;

        $this->end(
            $subscription,
            $unpaid ? SubscriptionStatus::Expired : SubscriptionStatus::Canceled,
            $unpaid ? SubscriptionCancelledNotification::UNPAID : SubscriptionCancelledNotification::ENDED,
        );

        return true;
    }

    /**
     * A hosted page of a gateway that runs subscriptions was completed: the
     * subscription it made is read from the gateway and brought in.
     */
    private function checkoutCompleted(GatewayEvent $event): bool
    {
        $checkout = $this->checkoutFor($event);

        if ($checkout === null) {
            return false;
        }

        $reference = $event->string('subscription_ref');

        if ($reference !== null && ($synced = $this->gateways->get($event->gateway)->subscriptionEvent($reference)) !== null) {
            $this->handle($synced);
        }

        if ($checkout->refresh()->isPending()) {
            $checkout->forceFill(['status' => BillingCheckout::COMPLETED, 'completed_at' => now()])->save();
        }

        return true;
    }

    private function methodSaved(GatewayEvent $event): bool
    {
        $checkout = $this->checkoutFor($event);

        if ($checkout === null) {
            return false;
        }

        $this->saveMethod(BillingCustomer::for($checkout->team), $event);

        if ($checkout->isPending()) {
            $checkout->forceFill(['status' => BillingCheckout::COMPLETED, 'completed_at' => now()])->save();

            $this->audit('billing.payment_method.updated', $checkout->team, ['gateway' => $event->gateway], null, $checkout->team);
        }

        return true;
    }

    private function refunded(GatewayEvent $event): bool
    {
        $ids = array_values(array_filter((array) ($event->data['payment_ids'] ?? []), 'is_string'));

        $payment = $ids === [] ? null : Payment::query()
            ->where('gateway', $event->gateway)
            ->where(function ($query) use ($ids): void {
                $query->whereIn('gateway_payment_id', $ids);

                foreach ($ids as $id) {
                    $query->orWhere('raw->payment_intent', $id)->orWhere('raw->charge', $id);
                }
            })
            ->first();

        if ($payment === null) {
            return false;
        }

        return $this->applyRefund($payment, $event->int('refunded_minor') ?? 0);
    }

    /**
     * Set what has been refunded from a payment so far. Never lowers it, so
     * repeated and late news changes nothing.
     */
    private function applyRefund(Payment $payment, int $refundedTotal): bool
    {
        $refundedTotal = min($payment->amount_minor, max($payment->refunded_minor, $refundedTotal));

        if ($refundedTotal === $payment->refunded_minor || ! $payment->status->wasPaid()) {
            return false;
        }

        $full = $refundedTotal >= $payment->amount_minor;

        $payment->forceFill([
            'refunded_minor' => $refundedTotal,
            'status' => $full ? PaymentStatus::Refunded : PaymentStatus::PartiallyRefunded,
        ])->save();

        if ($full && $payment->invoice !== null && $payment->invoice->status === InvoiceStatus::Paid) {
            $payment->invoice->forceFill(['status' => InvoiceStatus::Refunded])->save();
        }

        return true;
    }

    /*
    |--------------------------------------------------------------------------
    | State changes
    |--------------------------------------------------------------------------
    */

    /**
     * Start a paid subscription, in place of whatever the workspace was on.
     *
     * @param  array<string, mixed>  $attributes
     */
    private function activate(Team $team, PlanPrice $price, string $gateway, ?Coupon $coupon, array $attributes = []): Subscription
    {
        return DB::transaction(function () use ($team, $price, $gateway, $coupon, $attributes): Subscription {
            $start = CarbonImmutable::instance($attributes['current_period_start'] ?? now());

            $subscription = $this->replace($team, [
                'plan_id' => $price->plan_id,
                'plan_price_id' => $price->id,
                'gateway' => $gateway,
                'status' => SubscriptionStatus::Active,
                'current_period_start' => $start,
                'current_period_end' => self::periodEnd($start, $price->interval),
                ...$attributes,
            ]);

            // The first invoice already carried a one-time coupon; longer ones stay on.
            if ($coupon !== null && $this->coupons->redeem($coupon, $team, $subscription) && $coupon->duration !== Coupon::ONCE) {
                $subscription->forceFill(['coupon_id' => $coupon->id, 'coupon_ends_at' => $this->coupons->endsAt($coupon, $start)])->save();
            }

            BillingCustomer::for($team)->forceFill(['trial_used_at' => BillingCustomer::for($team)->trial_used_at ?? now()])->save();

            $this->audit('billing.subscription.started', $subscription, [
                'plan' => $price->plan->key, 'interval' => $price->interval, 'currency' => $price->currency, 'gateway' => $gateway, 'coupon' => $coupon?->code,
            ], "{$price->plan->name} ({$price->interval})");

            return $subscription;
        });
    }

    /**
     * End the workspace's live subscription and write the new one. One
     * transaction, so the workspace is never without a plan and never on two.
     *
     * @param  array<string, mixed>  $attributes
     */
    private function replace(Team $team, array $attributes): Subscription
    {
        return DB::transaction(function () use ($team, $attributes): Subscription {
            $team->subscriptions()->live()->get()->each->update([
                'status' => SubscriptionStatus::Canceled,
                'canceled_at' => now(),
                'ended_at' => now(),
                'pending_plan_price_id' => null,
                'next_dunning_at' => null,
            ]);

            $subscription = $team->subscriptions()->create($attributes);

            $this->entitlements->forget($team);
            $this->enforcement->apply($team);

            return $subscription;
        });
    }

    /**
     * Put a subscription on another price, now.
     */
    private function applyChange(Subscription $subscription, PlanPrice $to, DateTimeInterface $at, ?bool $restartPeriod = null): void
    {
        $from = $subscription->price;
        $restartPeriod ??= $from !== null && $from->interval !== $to->interval;
        $at = CarbonImmutable::instance($at);

        $subscription->forceFill([
            'plan_id' => $to->plan_id,
            'plan_price_id' => $to->id,
            'pending_plan_price_id' => null,
            ...($restartPeriod ? ['current_period_start' => $at, 'current_period_end' => self::periodEnd($at, $to->interval)] : []),
        ])->save();

        $subscription->unsetRelation('price')->unsetRelation('plan')->unsetRelation('pendingPrice');
        $this->entitlements->forget($subscription->team_id);

        // A downgrade that took effect, or an upgrade: pause what is over, let go what was waiting.
        $this->enforcement->apply($subscription->team);

        $this->audit('billing.subscription.plan_changed', $subscription, [
            'from' => $from?->plan->key, 'to' => $to->plan->key, 'interval' => $to->interval,
        ], ($from?->plan->name ?? 'No plan')." to {$to->plan->name}");
    }

    /**
     * End a subscription and put the workspace back on the default plan.
     */
    private function end(Subscription $subscription, SubscriptionStatus $status, ?string $notice = null): void
    {
        if (! $subscription->status->isLive()) {
            return;
        }

        $team = $subscription->team;

        DB::transaction(function () use ($subscription, $status, $team): void {
            $unpaid = $subscription->status === SubscriptionStatus::PastDue;

            $subscription->forceFill([
                'status' => $status,
                'ended_at' => now(),
                'canceled_at' => $subscription->canceled_at ?? now(),
                'pending_plan_price_id' => null,
                'next_dunning_at' => null,
            ])->save();

            // Whatever was still owed is written off; nothing is charged after the end.
            $subscription->invoices()->whereIn('status', [InvoiceStatus::Open->value, InvoiceStatus::Draft->value])->get()
                ->each(fn (Invoice $invoice) => $this->invoicing->close($invoice, $unpaid));

            // Back on the default plan. AssignPlan brings the workspace in line with it:
            // surplus channels paused, surplus flows off, posts over the allowance held.
            $this->assignPlan->toDefault($team);
            $this->entitlements->forget($team);

            $this->audit('billing.subscription.ended', $subscription, ['plan' => $subscription->plan->key, 'status' => $status->value, 'gateway' => $subscription->gateway], $subscription->plan->name);
        });

        if ($notice !== null) {
            $this->notify($team, new SubscriptionCancelledNotification($subscription, $notice));
        }
    }

    /*
    |--------------------------------------------------------------------------
    | Helpers
    |--------------------------------------------------------------------------
    */

    /**
     * Send the customer to a hosted page, remembering the visit.
     *
     * @param  Closure(): Data\HostedPage  $open
     *
     * @throws BillingException
     */
    private function openPage(BillingCheckout $checkout, ?Invoice $invoice, Closure $open): Outcome
    {
        // The id is needed for the return address before the page exists.
        if (! $checkout->exists) {
            $checkout->save();
        }

        if ($invoice !== null) {
            $checkout->forceFill(['invoice_id' => $invoice->id])->save();
        }

        try {
            $page = $open();
        } catch (GatewayException $e) {
            report($e);
            $this->closeCheckout($checkout, BillingCheckout::FAILED);

            throw new BillingException('The payment page could not be opened. Try again in a moment.');
        }

        // No reference: the gateway does not report back about this page, so there is nothing to wait for.
        if ($page->reference === null) {
            $checkout->delete();

            return Outcome::redirect($page->url);
        }

        $checkout->forceFill(['gateway_reference' => $page->reference])->save();

        // For a gateway that only takes payments, the page is a payment: keep
        // it, so whatever the gateway says about it finds its invoice.
        if ($invoice !== null && ! $this->gateways->get($checkout->gateway)->drivesRenewals()) {
            Payment::query()->firstOrCreate(
                ['gateway' => $checkout->gateway, 'gateway_payment_id' => $page->reference],
                ['team_id' => $checkout->team_id, 'invoice_id' => $invoice->id, 'status' => PaymentStatus::Pending, 'amount_minor' => $invoice->total_minor, 'currency' => $invoice->currency],
            );
        }

        return Outcome::redirect($page->url);
    }

    /**
     * Close a hosted page visit that came to nothing, with the draft invoice made for it.
     */
    public function closeCheckout(BillingCheckout $checkout, string $status): void
    {
        if (! $checkout->isPending()) {
            return;
        }

        $checkout->forceFill(['status' => $status])->save();

        $invoice = $checkout->invoice;

        // An invoice that was already issued (a past-due renewal) is still owed.
        if ($invoice !== null && $invoice->status === InvoiceStatus::Draft) {
            $this->invoicing->close($invoice);
        }
    }

    /**
     * A subscription that starts with nothing to pay still gets its (zero) invoice.
     */
    private function settleFreeInvoice(Subscription $subscription, Quote $quote, string $kind): void
    {
        $invoice = $this->invoicing->draft($subscription->team, $subscription, $quote, $kind, $subscription->gateway, [
            'plan_price_id' => $subscription->plan_price_id,
            'period_start' => $subscription->current_period_start,
            'period_end' => $subscription->current_period_end,
        ]);

        $this->invoicing->markPaid($invoice);
    }

    /**
     * Keep what may be shown of the payment method an event carries, and the
     * token to charge it with.
     */
    private function saveMethod(BillingCustomer $customer, GatewayEvent $event): void
    {
        $method = $event->data['method'] ?? null;
        $token = $event->string('token');

        if ($token !== null) {
            $customer->chip_token = $token;
        }

        if (is_array($method)) {
            // A one-off FPX or e-wallet payment does not replace a saved card.
            $replaces = $token !== null || $event->gateway !== 'chip' || blank($customer->chip_token);

            if ($replaces) {
                $customer->forceFill([
                    'pm_gateway' => $event->gateway,
                    'pm_type' => $method['type'] ?? null,
                    'pm_brand' => $method['brand'] ?? null,
                    'pm_last_four' => isset($method['last_four']) ? substr((string) $method['last_four'], -4) : null,
                    'pm_expires' => $method['expires'] ?? null,
                ]);
            }
        }

        if ($customer->isDirty()) {
            $customer->save();
        }
    }

    private function linkCustomer(Team $team, GatewayEvent $event): void
    {
        $customer = BillingCustomer::for($team);

        if ($event->gateway === 'stripe' && $customer->stripe_id === null && $event->string('customer_ref') !== null) {
            $customer->forceFill(['stripe_id' => $event->string('customer_ref')])->save();
        }

        $this->saveMethod($customer, $event);
    }

    private function checkoutFor(GatewayEvent $event): ?BillingCheckout
    {
        $reference = $event->string('checkout_ref');

        return $reference === null ? null : BillingCheckout::query()->where(['gateway' => $event->gateway, 'gateway_reference' => $reference])->first();
    }

    /**
     * The workspace an event is about, found by what the gateway calls it.
     */
    private function teamFor(GatewayEvent $event): ?Team
    {
        $reference = $event->string('subscription_ref');

        if ($reference !== null && ($subscription = Subscription::query()->where(['gateway' => $event->gateway, 'gateway_subscription_id' => $reference])->first()) !== null) {
            return $subscription->team;
        }

        $customer = $event->string('customer_ref');

        if ($customer === null) {
            return null;
        }

        return BillingCustomer::query()->where($event->gateway === 'stripe' ? 'stripe_id' : 'chip_client_id', $customer)->first()?->team;
    }

    /**
     * The subscription an event's gateway reference points at. One we have
     * not heard of yet is fetched from the gateway and brought in, so events
     * may arrive in any order.
     */
    private function gatewaySubscription(GatewayEvent $event): ?Subscription
    {
        $reference = $event->string('subscription_ref');

        if ($reference === null) {
            return null;
        }

        $find = fn (): ?Subscription => Subscription::query()->where(['gateway' => $event->gateway, 'gateway_subscription_id' => $reference])->first();

        if (($subscription = $find()) !== null) {
            return $subscription;
        }

        $synced = $this->gateways->get($event->gateway)->subscriptionEvent($reference);

        if ($synced !== null) {
            $this->handle($synced);
        }

        return $find();
    }

    /**
     * The invoice a past-due subscription is waiting to have paid.
     */
    public function openInvoice(Subscription $subscription): ?Invoice
    {
        return $subscription->invoices()->where('status', InvoiceStatus::Open->value)->latest('issued_at')->first();
    }

    private function gatewayOf(Subscription $subscription): ?Contracts\Gateway
    {
        return $this->gateways->has($subscription->gateway) ? $this->gateways->get($subscription->gateway) : null;
    }

    /**
     * @return list<string>
     */
    private function selfDrivenGateways(): array
    {
        $keys = [];

        foreach (['stripe', 'chip'] as $key) {
            if (! $this->gateways->get($key)->drivesRenewals()) {
                $keys[] = $key;
            }
        }

        return $keys;
    }

    /**
     * Call a gateway for something a person asked for, turning its refusal
     * into a sentence they can read.
     *
     * @template T
     *
     * @param  Closure(): T  $call
     * @return T
     *
     * @throws BillingException
     */
    private function atGateway(Closure $call): mixed
    {
        try {
            return $call();
        } catch (GatewayException $e) {
            if ($e->isDecline()) {
                throw new BillingException('Your card was declined, so nothing was changed. Update your payment method and try again.');
            }

            report($e);

            throw new BillingException($this->asAdmin
                ? ucfirst($e->gateway).' refused: '.$e->getMessage()
                : 'The payment provider could not do this right now. Nothing was changed; try again in a moment.');
        }
    }

    /**
     * @throws BillingException
     */
    private function assertSellable(PlanPrice $price): void
    {
        if ($price->status !== 'active' || $price->plan->status !== PlanStatus::Active || $price->amount_minor <= 0) {
            throw new BillingException('This plan is not available.');
        }
    }

    /**
     * @return array{description: string, amount_minor: int}
     */
    private static function planLine(PlanPrice $price): array
    {
        return [
            'description' => $price->plan->name.' plan, '.($price->interval === 'year' ? 'yearly' : 'monthly'),
            'amount_minor' => $price->amount_minor,
        ];
    }

    public static function periodEnd(DateTimeInterface $start, string $interval): CarbonInterface
    {
        $start = CarbonImmutable::instance($start);

        return $interval === 'year' ? $start->addYearNoOverflow() : $start->addMonthNoOverflow();
    }

    private static function time(mixed $unix): ?CarbonImmutable
    {
        return is_numeric($unix) ? CarbonImmutable::createFromTimestamp((int) $unix) : null;
    }

    private function notify(?Team $team, Notification $notification): void
    {
        $owner = $team?->owner();

        if ($owner instanceof User) {
            $owner->notify($notification);
        }
    }

    /**
     * @param  array<string, mixed>  $changes
     */
    private function audit(string $action, Model $subject, array $changes, ?string $summary, ?Team $team = null): void
    {
        $team ??= $subject instanceof Subscription ? $subject->team : ($subject instanceof Team ? $subject : null);

        $this->asAdmin
            ? Audit::admin($action, $subject, $changes, team: $team, summary: $summary)
            : Audit::record($action, $subject, $changes, team: $team, summary: $summary);
    }
}
