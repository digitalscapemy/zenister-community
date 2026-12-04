<?php

namespace App\Billing\Contracts;

use App\Billing\Data\ChargeResult;
use App\Billing\Data\GatewayEvent;
use App\Billing\Data\HostedPage;
use App\Billing\Data\Quote;
use App\Billing\Data\ReturnUrls;
use App\Billing\Exceptions\GatewayException;
use App\Billing\Exceptions\InvalidWebhook;
use App\Models\BillingCheckout;
use App\Models\BillingCustomer;
use App\Models\Coupon;
use App\Models\Invoice;
use App\Models\Payment;
use App\Models\PlanPrice;
use App\Models\Subscription;
use DateTimeInterface;
use Illuminate\Http\Request;

/**
 * A payment gateway. One class per gateway holds every request it sends and
 * every response and webhook it reads; nothing else in the app knows a
 * gateway's field names.
 *
 * A gateway never changes a subscription, invoice or payment itself. It
 * talks to the outside and reports what happened as GatewayEvents;
 * App\Billing\Subscriptions decides what that means.
 *
 * Two kinds of gateway exist, told apart by drivesRenewals():
 *   - one that runs subscriptions itself (Stripe Billing): it issues the
 *     invoices, charges renewals, and tells us through webhooks;
 *   - one that only takes payments (CHIP): Zenister issues the invoices and
 *     charges the saved payment method when a period ends.
 *
 * Every method that calls the gateway may throw GatewayException.
 */
interface Gateway
{
    /** "stripe" or "chip": the value stored in `subscriptions.gateway`. */
    public function key(): string;

    /** The name shown to people. */
    public function label(): string;

    /** One line for the gateway picker: what can be paid with. */
    public function description(): string;

    /** Whether the keys needed to take a payment are set in /admin. */
    public function isConfigured(): bool;

    public function supportsCurrency(string $currency): bool;

    /**
     * True when the gateway issues invoices and charges renewals itself.
     * False when Zenister does, with chargeInvoice().
     */
    public function drivesRenewals(): bool;

    /**
     * Open the hosted page that starts a subscription to `$price`.
     *
     * The quote is what Zenister worked out for the first invoice. A gateway
     * that only takes payments charges exactly `$quote->total` and saves the
     * payment method for renewals; one that runs subscriptions is given the
     * price, coupon and tax rate and does its own sums.
     *
     * @throws GatewayException
     */
    public function subscribePage(BillingCheckout $checkout, PlanPrice $price, Quote $quote, ?Coupon $coupon, ReturnUrls $urls): HostedPage;

    /**
     * Open a hosted page where one open invoice is paid, saving the payment
     * method used.
     *
     * @throws GatewayException
     */
    public function invoicePage(BillingCheckout $checkout, Invoice $invoice, ReturnUrls $urls): HostedPage;

    /**
     * Open a hosted page where the customer saves a new payment method
     * without paying anything.
     *
     * @throws GatewayException
     */
    public function paymentMethodPage(BillingCheckout $checkout, ReturnUrls $urls): HostedPage;

    /**
     * Charge an open invoice to the saved payment method, with nobody present.
     * A decline is an answer, not an exception.
     *
     * @throws GatewayException
     */
    public function chargeInvoice(Invoice $invoice, BillingCustomer $customer): ChargeResult;

    /**
     * Gateways that run subscriptions: move the subscription to `$to` now and
     * charge the prorated difference, or fail without changing anything.
     * Others: nothing to do, Zenister invoices the difference itself.
     *
     * @throws GatewayException
     */
    public function swap(Subscription $subscription, PlanPrice $to, DateTimeInterface $at): void;

    /**
     * Gateways that run subscriptions: schedule the move to `$to` for the end
     * of the paid period, or call a scheduled move off (`$to` null).
     *
     * @return array<string, mixed> Values to keep in `subscriptions.meta`.
     *
     * @throws GatewayException
     */
    public function scheduleSwap(Subscription $subscription, ?PlanPrice $to): array;

    /**
     * Stop renewing: at the end of the paid period, or right now.
     *
     * @throws GatewayException
     */
    public function cancel(Subscription $subscription, bool $atPeriodEnd): void;

    /**
     * Undo a cancellation that has not taken effect yet.
     *
     * @throws GatewayException
     */
    public function resume(Subscription $subscription): void;

    /**
     * Put a coupon on a running subscription, from its next invoice on.
     *
     * @throws GatewayException
     */
    public function applyCoupon(Subscription $subscription, Coupon $coupon): void;

    /**
     * Give money back. Returns the total refunded from this payment so far.
     *
     * @throws GatewayException
     */
    public function refund(Payment $payment, int $amountMinor): int;

    /**
     * The gateway's own self-service page (Stripe customer portal), or null
     * when it has none and the billing screen does the job.
     *
     * @throws GatewayException
     */
    public function portalUrl(BillingCustomer $customer, string $returnUrl): ?string;

    /**
     * Ask the gateway what became of a hosted page visit, as events. Called
     * when the customer comes back, in case the webhook is slower than they are.
     *
     * @return list<GatewayEvent>
     *
     * @throws GatewayException
     */
    public function checkoutEvents(BillingCheckout $checkout): array;

    /**
     * The current state of a subscription the gateway runs, as a
     * SUBSCRIPTION_SYNCED or SUBSCRIPTION_ENDED event. Null for gateways
     * that do not run subscriptions.
     *
     * @throws GatewayException
     */
    public function subscriptionEvent(string $reference): ?GatewayEvent;

    /**
     * Verify the signature of an incoming webhook and read it.
     *
     * @throws InvalidWebhook
     */
    public function parseWebhook(Request $request): GatewayEvent;
}
