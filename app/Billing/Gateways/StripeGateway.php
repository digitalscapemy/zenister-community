<?php

namespace App\Billing\Gateways;

use App\Billing\Contracts\Gateway;
use App\Billing\Data\ChargeResult;
use App\Billing\Data\GatewayEvent;
use App\Billing\Data\HostedPage;
use App\Billing\Data\Quote;
use App\Billing\Data\ReturnUrls;
use App\Billing\Exceptions\GatewayException;
use App\Billing\Exceptions\InvalidWebhook;
use App\Billing\Money;
use App\Billing\Tax;
use App\Models\BillingCheckout;
use App\Models\BillingCustomer;
use App\Models\Coupon;
use App\Models\Invoice;
use App\Models\Payment;
use App\Models\PlanPrice;
use App\Models\Subscription;
use DateTimeInterface;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Http;

/**
 * Stripe: cards, any currency. Stripe Billing runs the subscription (it
 * issues the invoices and charges renewals), Stripe Checkout is the hosted
 * payment page and the Customer Portal is where a card is changed.
 *
 * Everything Zenister knows about Stripe's API is in this file:
 *
 *   POST   /v1/customers                          create the customer
 *   POST   /v1/prices                             a price for a plan price (made once, id remembered)
 *   POST   /v1/coupons                            a coupon for a coupon (made once)
 *   POST   /v1/tax_rates                          the SST rate (made once per rate)
 *   POST   /v1/checkout/sessions                  hosted page, mode=subscription
 *   GET    /v1/checkout/sessions/{id}             what became of a visit
 *   GET    /v1/subscriptions/{id}                 current state (expand default_payment_method)
 *   POST   /v1/subscriptions/{id}                 swap price, cancel at period end, resume, coupon
 *   DELETE /v1/subscriptions/{id}                 cancel now
 *   POST   /v1/subscription_schedules             from_subscription, for a downgrade at period end
 *   POST   /v1/subscription_schedules/{id}        the two phases
 *   POST   /v1/subscription_schedules/{id}/release  call a scheduled downgrade off
 *   POST   /v1/invoices/{id}/pay                  retry an open invoice
 *   POST   /v1/refunds                            refund
 *   POST   /v1/billing_portal/sessions            customer portal
 *
 * Webhook events read: checkout.session.completed, customer.subscription.created,
 * customer.subscription.updated, customer.subscription.deleted, invoice.paid,
 * invoice.payment_failed, charge.refunded. Anything else is acknowledged and ignored.
 *
 * Requests are form-encoded, authenticated with the secret key as a bearer
 * token, and pinned to one API version (config `billing.stripe.version`).
 */
class StripeGateway implements Gateway
{
    public const KEY = 'stripe';

    public function __construct(private GatewayRefs $refs, private Tax $tax) {}

    public function key(): string
    {
        return self::KEY;
    }

    public function label(): string
    {
        return 'Card';
    }

    public function description(): string
    {
        return 'Visa, Mastercard, American Express and more, through Stripe.';
    }

    public function isConfigured(): bool
    {
        return filled(config('services.stripe.secret'));
    }

    public function supportsCurrency(string $currency): bool
    {
        return in_array(strtoupper($currency), (array) config('billing.currencies', []), true);
    }

    public function drivesRenewals(): bool
    {
        return true;
    }

    public function subscribePage(BillingCheckout $checkout, PlanPrice $price, Quote $quote, ?Coupon $coupon, ReturnUrls $urls): HostedPage
    {
        $customer = BillingCustomer::for($checkout->team);

        $metadata = [
            'team_id' => (string) $checkout->team_id,
            'plan_price_id' => $price->id,
            'checkout_id' => $checkout->id,
        ];

        $subscription = ['metadata' => $metadata];

        if ($quote->taxRate > 0) {
            $subscription['default_tax_rates'] = [$this->taxRateId($quote->taxRate, $quote->taxInclusive)];
        }

        $session = $this->post('/checkout/sessions', [
            'mode' => 'subscription',
            'customer' => $this->customerId($customer),
            'client_reference_id' => $checkout->id,
            'success_url' => $urls->success,
            'cancel_url' => $urls->cancel,
            'line_items' => [['price' => $this->priceId($price), 'quantity' => 1]],
            'subscription_data' => $subscription,
            'metadata' => $metadata,
            ...($coupon === null ? [] : ['discounts' => [['coupon' => $this->couponId($coupon)]]]),
        ], "checkout-{$checkout->id}");

        return new HostedPage((string) $session['url'], (string) $session['id']);
    }

    /**
     * Stripe hosts a page for every invoice it issues; no session is needed.
     */
    public function invoicePage(BillingCheckout $checkout, Invoice $invoice, ReturnUrls $urls): HostedPage
    {
        if (blank($invoice->hosted_url)) {
            throw new GatewayException(self::KEY, 'Stripe has no payment page for this invoice.');
        }

        return new HostedPage((string) $invoice->hosted_url);
    }

    /**
     * Cards are changed in Stripe's customer portal.
     */
    public function paymentMethodPage(BillingCheckout $checkout, ReturnUrls $urls): HostedPage
    {
        return new HostedPage((string) $this->portalUrl(BillingCustomer::for($checkout->team), $urls->success));
    }

    public function chargeInvoice(Invoice $invoice, BillingCustomer $customer): ChargeResult
    {
        if (blank($invoice->gateway_invoice_id)) {
            return new ChargeResult(ChargeResult::FAILED, failureMessage: 'This invoice is not known to Stripe.');
        }

        try {
            $paid = $this->post("/invoices/{$invoice->gateway_invoice_id}/pay", [], "pay-{$invoice->id}-".now()->format('YmdH'));
        } catch (GatewayException $e) {
            if ($e->isDecline()) {
                return new ChargeResult(ChargeResult::FAILED, failureCode: $e->declineCode ?? $e->errorCode, failureMessage: $e->getMessage());
            }

            throw $e;
        }

        if (($paid['status'] ?? null) !== 'paid') {
            return new ChargeResult(ChargeResult::PENDING, self::paymentIdOf($paid));
        }

        $event = $this->invoiceEvent('pay:'.$paid['id'], 'invoice.paid', GatewayEvent::PAYMENT_SUCCEEDED, now()->getTimestamp(), $paid);

        return new ChargeResult(ChargeResult::SUCCEEDED, $event->string('payment_id'), $event);
    }

    public function swap(Subscription $subscription, PlanPrice $to, DateTimeInterface $at): void
    {
        $reference = (string) $subscription->gateway_subscription_id;
        $current = $this->get("/subscriptions/{$reference}");

        $this->post("/subscriptions/{$reference}", [
            'items' => [['id' => (string) Arr::get($current, 'items.data.0.id'), 'price' => $this->priceId($to)]],
            // Invoice and charge the difference now; if the charge fails, change nothing.
            'proration_behavior' => 'always_invoice',
            'payment_behavior' => 'error_if_incomplete',
            'proration_date' => $at->getTimestamp(),
            'cancel_at_period_end' => false,
            'metadata' => ['plan_price_id' => $to->id],
        ]);
    }

    public function scheduleSwap(Subscription $subscription, ?PlanPrice $to): array
    {
        $reference = (string) $subscription->gateway_subscription_id;

        // Stripe is asked what is scheduled, not our own notes: a schedule
        // releases itself once its last phase is over.
        $existing = self::id($this->get("/subscriptions/{$reference}")['schedule'] ?? null);

        if ($existing !== null) {
            $this->post("/subscription_schedules/{$existing}/release");
        }

        if ($to === null) {
            return ['schedule_ref' => null];
        }

        $schedule = $this->post('/subscription_schedules', ['from_subscription' => $reference]);
        $phase = (array) Arr::get($schedule, 'phases.0', []);
        $taxRates = array_values(array_filter(array_map(
            fn ($rate) => is_array($rate) ? ($rate['id'] ?? null) : $rate,
            (array) ($phase['default_tax_rates'] ?? []),
        )));

        $this->post("/subscription_schedules/{$schedule['id']}", [
            // When the second phase is over, the subscription simply carries on with it.
            'end_behavior' => 'release',
            'proration_behavior' => 'none',
            'phases' => [
                [
                    'items' => [['price' => (string) Arr::get($phase, 'items.0.price'), 'quantity' => 1]],
                    'start_date' => (int) ($phase['start_date'] ?? 0),
                    'end_date' => (int) ($phase['end_date'] ?? 0),
                    ...($taxRates === [] ? [] : ['default_tax_rates' => $taxRates]),
                ],
                [
                    'items' => [['price' => $this->priceId($to), 'quantity' => 1]],
                    'iterations' => 1,
                    'metadata' => ['plan_price_id' => $to->id],
                    ...($taxRates === [] ? [] : ['default_tax_rates' => $taxRates]),
                ],
            ],
        ]);

        return ['schedule_ref' => (string) $schedule['id']];
    }

    public function cancel(Subscription $subscription, bool $atPeriodEnd): void
    {
        $reference = (string) $subscription->gateway_subscription_id;

        if ($atPeriodEnd) {
            $this->post("/subscriptions/{$reference}", ['cancel_at_period_end' => true]);

            return;
        }

        try {
            $this->send('delete', "/subscriptions/{$reference}");
        } catch (GatewayException $e) {
            // Already gone at Stripe: that is what was asked for.
            if ($e->status !== 404) {
                throw $e;
            }
        }
    }

    public function resume(Subscription $subscription): void
    {
        $this->post("/subscriptions/{$subscription->gateway_subscription_id}", ['cancel_at_period_end' => false]);
    }

    public function applyCoupon(Subscription $subscription, Coupon $coupon): void
    {
        $this->post("/subscriptions/{$subscription->gateway_subscription_id}", [
            'discounts' => [['coupon' => $this->couponId($coupon)]],
        ]);
    }

    public function refund(Payment $payment, int $amountMinor): int
    {
        $id = $payment->gateway_payment_id;
        $target = match (true) {
            str_starts_with($id, 'pi_') => ['payment_intent' => $id],
            str_starts_with($id, 'ch_') => ['charge' => $id],
            filled($payment->raw['payment_intent'] ?? null) => ['payment_intent' => (string) $payment->raw['payment_intent']],
            filled($payment->raw['charge'] ?? null) => ['charge' => (string) $payment->raw['charge']],
            default => throw new GatewayException(self::KEY, 'Stripe did not tell us which charge paid this invoice. Refund it in the Stripe dashboard.'),
        };

        $this->post('/refunds', [...$target, 'amount' => $amountMinor], "refund-{$payment->id}-{$payment->refunded_minor}-{$amountMinor}");

        return $payment->refunded_minor + $amountMinor;
    }

    public function portalUrl(BillingCustomer $customer, string $returnUrl): ?string
    {
        $session = $this->post('/billing_portal/sessions', [
            'customer' => $this->customerId($customer),
            'return_url' => $returnUrl,
        ]);

        return (string) $session['url'];
    }

    public function checkoutEvents(BillingCheckout $checkout): array
    {
        if (blank($checkout->gateway_reference)) {
            return [];
        }

        $session = $this->get("/checkout/sessions/{$checkout->gateway_reference}");

        if (($session['status'] ?? null) !== 'complete') {
            return [];
        }

        return [$this->sessionEvent('session:'.$session['id'], 'checkout.session.completed', now()->getTimestamp(), $session)];
    }

    public function subscriptionEvent(string $reference): ?GatewayEvent
    {
        $subscription = $this->get("/subscriptions/{$reference}", ['expand' => ['default_payment_method']]);

        return $this->subscriptionEventFrom('sync:'.$reference.':'.now()->getTimestamp(), 'customer.subscription.updated', now()->getTimestamp(), $subscription);
    }

    public function parseWebhook(Request $request): GatewayEvent
    {
        $secret = config('services.stripe.webhook_secret');

        if (! is_string($secret) || $secret === '') {
            throw InvalidWebhook::notConfigured('Stripe');
        }

        $body = $request->getContent();

        if (! StripeSignature::isValid($body, (string) $request->header('Stripe-Signature', ''), $secret, (int) config('billing.stripe.webhook_tolerance', 300), now()->getTimestamp())) {
            throw InvalidWebhook::badSignature();
        }

        $event = json_decode($body, true);
        $object = is_array($event) ? Arr::get($event, 'data.object') : null;

        if (! is_array($event) || ! is_string($event['id'] ?? null) || ! is_string($event['type'] ?? null) || ! is_array($object)) {
            throw InvalidWebhook::malformed();
        }

        $id = $event['id'];
        $type = $event['type'];
        $at = (int) ($event['created'] ?? time());

        return match ($type) {
            'checkout.session.completed' => $this->sessionEvent($id, $type, $at, $object),
            'customer.subscription.created', 'customer.subscription.updated' => $this->subscriptionEventFrom($id, $type, $at, $object),
            'customer.subscription.deleted' => $this->subscriptionEventFrom($id, $type, $at, $object, ended: true),
            'invoice.paid' => $this->invoiceEvent($id, $type, GatewayEvent::PAYMENT_SUCCEEDED, $at, $object),
            'invoice.payment_failed' => $this->invoiceEvent($id, $type, GatewayEvent::PAYMENT_FAILED, $at, $object),
            'charge.refunded' => new GatewayEvent(self::KEY, $id, $type, GatewayEvent::REFUNDED, $at, [
                'payment_ids' => array_values(array_filter([self::id($object['payment_intent'] ?? null), self::id($object['id'] ?? null)])),
                'refunded_minor' => (int) ($object['amount_refunded'] ?? 0),
            ], self::summary($object)),
            default => new GatewayEvent(self::KEY, $id, $type, GatewayEvent::IGNORED, $at, [], self::summary($object)),
        };
    }

    /**
     * The id a payment for an invoice is known by, the same whether it is
     * read from a webhook or from an API answer.
     *
     * @param  array<string, mixed>  $invoice
     */
    public static function paymentIdOf(array $invoice): string
    {
        return self::id($invoice['payment_intent'] ?? null)
            ?? self::id($invoice['charge'] ?? null)
            ?? (string) ($invoice['id'] ?? '');
    }

    /**
     * @param  array<string, mixed>  $session
     */
    private function sessionEvent(string $id, string $type, int $at, array $session): GatewayEvent
    {
        return new GatewayEvent(self::KEY, $id, $type, GatewayEvent::CHECKOUT_COMPLETED, $at, [
            'checkout_ref' => self::id($session['id'] ?? null),
            'checkout_id' => self::id($session['client_reference_id'] ?? null),
            'subscription_ref' => self::id($session['subscription'] ?? null),
            'customer_ref' => self::id($session['customer'] ?? null),
        ], self::summary($session));
    }

    /**
     * @param  array<string, mixed>  $subscription
     */
    private function subscriptionEventFrom(string $id, string $type, int $at, array $subscription, bool $ended = false): GatewayEvent
    {
        $stripeStatus = (string) ($subscription['status'] ?? '');
        $ended = $ended || in_array($stripeStatus, ['canceled', 'incomplete_expired'], true);

        $status = match ($stripeStatus) {
            'active', 'trialing' => 'active',
            'past_due', 'unpaid', 'paused' => 'past_due',
            default => 'incomplete',
        };

        $priceRef = self::id(Arr::get($subscription, 'items.data.0.price'));
        $method = Arr::get($subscription, 'default_payment_method');

        return new GatewayEvent(self::KEY, $id, $type, $ended ? GatewayEvent::SUBSCRIPTION_ENDED : GatewayEvent::SUBSCRIPTION_SYNCED, $at, [
            'subscription_ref' => self::id($subscription['id'] ?? null),
            'customer_ref' => self::id($subscription['customer'] ?? null),
            'status' => $status,
            'price_ref' => $priceRef,
            // The price the subscription is on now; metadata is only what it started on.
            'plan_price_id' => ($priceRef === null ? null : $this->planPriceIdFor($priceRef)) ?? self::id(Arr::get($subscription, 'metadata.plan_price_id')),
            'team_id' => self::id(Arr::get($subscription, 'metadata.team_id')),
            'checkout_id' => self::id(Arr::get($subscription, 'metadata.checkout_id')),
            // Newer API versions keep the period on the item instead of the subscription.
            'period_start' => $subscription['current_period_start'] ?? Arr::get($subscription, 'items.data.0.current_period_start'),
            'period_end' => $subscription['current_period_end'] ?? Arr::get($subscription, 'items.data.0.current_period_end'),
            'cancel_at_period_end' => (bool) ($subscription['cancel_at_period_end'] ?? false),
            'schedule_ref' => self::id($subscription['schedule'] ?? null),
            'method' => is_array($method) ? self::method($method) : null,
        ], self::summary($subscription));
    }

    /**
     * @param  array<string, mixed>  $invoice
     */
    private function invoiceEvent(string $id, string $type, string $kind, int $at, array $invoice): GatewayEvent
    {
        $lines = array_values(array_filter((array) Arr::get($invoice, 'lines.data', []), 'is_array'));
        $periodLine = Arr::last($lines) ?? [];
        $succeeded = $kind === GatewayEvent::PAYMENT_SUCCEEDED;

        $tax = $invoice['tax'] ?? null;

        if (! is_numeric($tax)) {
            $tax = array_sum(array_map(
                fn ($row) => is_array($row) ? (int) ($row['amount'] ?? 0) : 0,
                (array) ($invoice['total_tax_amounts'] ?? $invoice['total_taxes'] ?? []),
            ));
        }

        $subtotal = (int) ($invoice['subtotal'] ?? 0);
        $taxed = max(0, $subtotal - self::sum($invoice['total_discount_amounts'] ?? []));

        return new GatewayEvent(self::KEY, $id, $type, $kind, $at, [
            'payment_id' => self::paymentIdOf($invoice),
            'amount_minor' => (int) ($succeeded ? ($invoice['amount_paid'] ?? 0) : ($invoice['amount_due'] ?? 0)),
            'currency' => strtoupper((string) ($invoice['currency'] ?? '')),
            'paid_at' => Arr::get($invoice, 'status_transitions.paid_at') ?? $at,
            // Newer API versions moved the subscription under `parent`.
            'subscription_ref' => self::id($invoice['subscription'] ?? null) ?? self::id(Arr::get($invoice, 'parent.subscription_details.subscription')),
            'customer_ref' => self::id($invoice['customer'] ?? null),
            'refs' => array_filter([
                'invoice' => self::id($invoice['id'] ?? null),
                'payment_intent' => self::id($invoice['payment_intent'] ?? null),
                'charge' => self::id($invoice['charge'] ?? null),
            ]),
            'invoice' => [
                'id' => self::id($invoice['id'] ?? null),
                'reason' => (string) ($invoice['billing_reason'] ?? ''),
                'subtotal_minor' => $subtotal,
                'discount_minor' => self::sum($invoice['total_discount_amounts'] ?? []),
                'tax_minor' => (int) $tax,
                'total_minor' => (int) ($invoice['total'] ?? 0),
                'tax_rate' => $taxed > 0 && (int) $tax > 0 ? number_format((int) $tax * 100 / $taxed, 2, '.', '') : '0',
                'hosted_url' => self::id($invoice['hosted_invoice_url'] ?? null),
                'period_start' => Arr::get($periodLine, 'period.start'),
                'period_end' => Arr::get($periodLine, 'period.end'),
                'lines' => array_map(fn (array $line): array => [
                    'description' => (string) ($line['description'] ?? 'Subscription'),
                    'amount_minor' => (int) ($line['amount'] ?? 0),
                ], $lines),
            ],
            'failure_code' => self::id(Arr::get($invoice, 'last_finalization_error.code')),
            'failure_message' => null,
        ], self::summary($invoice));
    }

    private function customerId(BillingCustomer $customer): string
    {
        if (filled($customer->stripe_id)) {
            return (string) $customer->stripe_id;
        }

        $team = $customer->team;
        $owner = $team->owner();

        $created = $this->post('/customers', array_filter([
            'name' => $customer->legal_name ?: $team->name,
            'email' => $customer->email ?: $owner?->getAttribute('email'),
            'metadata' => ['team_id' => (string) $team->id],
        ]), "customer-{$customer->id}");

        $customer->forceFill(['stripe_id' => (string) $created['id']])->save();

        return (string) $created['id'];
    }

    /**
     * The Stripe price for a plan price: the one an admin linked, else one
     * made here once and remembered.
     */
    private function priceId(PlanPrice $price): string
    {
        if (filled($price->stripe_price_id)) {
            return (string) $price->stripe_price_id;
        }

        $mode = $this->mode();

        if ($known = $this->refs->get(self::KEY, $mode, 'price', $price->id)) {
            return $known;
        }

        $created = $this->post('/prices', [
            'currency' => strtolower($price->currency),
            'unit_amount' => $price->amount_minor,
            'recurring' => ['interval' => $price->interval],
            'product_data' => ['name' => trim(config('app.name').' '.$price->plan->name)],
            'metadata' => ['plan_price_id' => $price->id],
        ], "price-{$mode}-{$price->id}");

        $this->refs->put(self::KEY, $mode, 'price', $price->id, (string) $created['id']);

        return (string) $created['id'];
    }

    private function planPriceIdFor(string $stripePrice): ?string
    {
        return $this->refs->localKey(self::KEY, $this->mode(), 'price', $stripePrice)
            ?? PlanPrice::query()->where('stripe_price_id', $stripePrice)->value('id');
    }

    private function couponId(Coupon $coupon): string
    {
        $mode = $this->mode();

        if ($known = $this->refs->get(self::KEY, $mode, 'coupon', $coupon->id)) {
            return $known;
        }

        $created = $this->post('/coupons', array_filter([
            'name' => mb_substr($coupon->name, 0, 40),
            'duration' => $coupon->duration,
            'duration_in_months' => $coupon->duration === Coupon::REPEATING ? $coupon->duration_months : null,
            'percent_off' => $coupon->isPercent() ? Money::basisPointsToPercent($coupon->percentBasisPoints()) : null,
            'amount_off' => $coupon->isPercent() ? null : $coupon->amount_off_minor,
            'currency' => $coupon->isPercent() ? null : strtolower((string) $coupon->currency),
            'metadata' => ['coupon_id' => $coupon->id, 'code' => $coupon->code],
        ], fn ($value) => $value !== null), "coupon-{$mode}-{$coupon->id}");

        $this->refs->put(self::KEY, $mode, 'coupon', $coupon->id, (string) $created['id']);

        return (string) $created['id'];
    }

    private function taxRateId(int $basisPoints, bool $inclusive): string
    {
        $mode = $this->mode();
        $key = $basisPoints.':'.($inclusive ? 'inclusive' : 'exclusive');

        if ($known = $this->refs->get(self::KEY, $mode, 'tax_rate', $key)) {
            return $known;
        }

        $created = $this->post('/tax_rates', [
            'display_name' => $this->tax->label(),
            'percentage' => Money::basisPointsToPercent($basisPoints),
            'inclusive' => $inclusive,
            'country' => strtoupper((string) config('billing.tax.country', 'MY')),
        ], "tax-{$mode}-{$key}");

        $this->refs->put(self::KEY, $mode, 'tax_rate', $key, (string) $created['id']);

        return (string) $created['id'];
    }

    private function mode(): string
    {
        return config('services.stripe.mode') === 'live' ? 'live' : 'test';
    }

    /**
     * @param  array<string, mixed>  $query
     * @return array<string, mixed>
     */
    private function get(string $path, array $query = []): array
    {
        return $this->send('get', $path, $query);
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private function post(string $path, array $data = [], ?string $idempotencyKey = null): array
    {
        return $this->send('post', $path, $data, $idempotencyKey);
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private function send(string $method, string $path, array $data = [], ?string $idempotencyKey = null): array
    {
        $request = $this->client();

        if ($idempotencyKey !== null) {
            $request = $request->withHeaders(['Idempotency-Key' => $idempotencyKey]);
        }

        try {
            /** @var Response $response */
            $response = $request->{$method}($path, self::encode($data));
        } catch (ConnectionException) {
            throw new GatewayException(self::KEY, 'Stripe could not be reached.');
        }

        if ($response->failed()) {
            throw new GatewayException(
                self::KEY,
                (string) ($response->json('error.message') ?? 'Stripe refused the request.'),
                $response->status(),
                self::id($response->json('error.code')),
                self::id($response->json('error.decline_code')),
            );
        }

        return (array) $response->json();
    }

    private function client(): PendingRequest
    {
        return Http::baseUrl((string) config('billing.stripe.base_url'))
            ->withToken((string) config('services.stripe.secret'))
            ->withHeaders(['Stripe-Version' => (string) config('billing.stripe.version')])
            ->asForm()
            ->acceptJson()
            ->connectTimeout(5)
            ->timeout(25);
    }

    /**
     * Stripe reads "true" and "false", not 1 and 0.
     *
     * @param  array<array-key, mixed>  $data
     * @return array<array-key, mixed>
     */
    private static function encode(array $data): array
    {
        foreach ($data as $key => $value) {
            if (is_bool($value)) {
                $data[$key] = $value ? 'true' : 'false';
            } elseif (is_array($value)) {
                $data[$key] = self::encode($value);
            }
        }

        return $data;
    }

    /**
     * A reference that may arrive as an id or as the expanded object.
     */
    private static function id(mixed $value): ?string
    {
        if (is_array($value)) {
            $value = $value['id'] ?? null;
        }

        return is_string($value) && $value !== '' ? $value : null;
    }

    /**
     * @param  mixed  $rows  A list of {amount: int}.
     */
    private static function sum(mixed $rows): int
    {
        return array_sum(array_map(fn ($row) => is_array($row) ? (int) ($row['amount'] ?? 0) : 0, (array) $rows));
    }

    /**
     * A saved card, reduced to what may be shown: brand, last four digits, expiry.
     *
     * @param  array<string, mixed>  $method
     * @return array{type: string, brand: string|null, last_four: string|null, expires: string|null}
     */
    private static function method(array $method): array
    {
        $card = (array) ($method['card'] ?? []);
        $month = $card['exp_month'] ?? null;
        $year = $card['exp_year'] ?? null;

        return [
            'type' => (string) ($method['type'] ?? 'card'),
            'brand' => self::id($card['brand'] ?? null),
            'last_four' => self::id($card['last4'] ?? null),
            'expires' => is_numeric($month) && is_numeric($year) ? sprintf('%02d/%d', $month, $year) : null,
        ];
    }

    /**
     * What is kept of a Stripe object in the event log: enough to recognise
     * it, nothing about the customer or the card.
     *
     * @param  array<string, mixed>  $object
     * @return array<string, mixed>
     */
    private static function summary(array $object): array
    {
        return array_filter([
            ...Arr::only($object, ['id', 'object', 'status', 'billing_reason', 'amount_paid', 'amount_due', 'amount_refunded', 'currency', 'cancel_at_period_end', 'current_period_start', 'current_period_end', 'client_reference_id', 'mode']),
            'customer' => self::id($object['customer'] ?? null),
            'subscription' => self::id($object['subscription'] ?? null),
            'payment_intent' => self::id($object['payment_intent'] ?? null),
            'price' => self::id(Arr::get($object, 'items.data.0.price')),
            'metadata' => is_array($object['metadata'] ?? null) ? $object['metadata'] : null,
        ], fn ($value) => $value !== null);
    }
}
