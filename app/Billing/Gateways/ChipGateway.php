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
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;

/**
 * CHIP (chip-in.asia): FPX online banking, Malaysian cards and e-wallets,
 * in MYR. CHIP takes payments ("purchases") and can keep a card as a
 * recurring token, but it has no subscriptions: Zenister issues each invoice
 * and charges the token when a period ends (see App\Billing\Subscriptions).
 *
 * Everything Zenister knows about CHIP's API is in this file:
 *
 *   POST /purchases/                     create a purchase; answers with `checkout_url`
 *   GET  /purchases/{id}/                what became of it
 *   POST /purchases/{id}/charge/         pay it with a saved card: {"recurring_token": "<purchase id>"}
 *   POST /purchases/{id}/refund/         refund: {"amount": <minor units>}
 *   GET  /public_key/                    the key purchase callbacks are signed with
 *
 * A card is saved by creating the purchase with `force_recurring: true`;
 * once paid, that purchase's own id is the recurring token. A card is saved
 * without a payment by a purchase of 0 with `skip_capture: true`. FPX and
 * e-wallet payments leave no token, so their renewals are paid by hand from
 * an emailed link.
 *
 * Callbacks and webhooks carry the purchase object with an `event_type`;
 * read here: purchase.paid, purchase.payment_failure, purchase.preauthorized,
 * purchase.refunded / payment.refunded. Anything else is acknowledged and ignored.
 *
 * Requests are JSON, authenticated with the API key as a bearer token.
 * Amounts are minor units (sen). Test and live differ by key only.
 */
class ChipGateway implements Gateway
{
    public const KEY = 'chip';

    /** Purchase statuses that mean the money was taken. */
    private const PAID = ['paid', 'cleared', 'settled'];

    /** Purchase statuses that mean this purchase will never be paid. */
    private const DEAD = ['error', 'cancelled', 'expired', 'blocked', 'overdue'];

    /** `transaction_data.payment_method` values that are cards. */
    private const CARDS = ['visa', 'mastercard', 'maestro', 'amex', 'mada', 'unionpay', 'jcb'];

    public function key(): string
    {
        return self::KEY;
    }

    public function label(): string
    {
        return 'FPX, card or e-wallet';
    }

    public function description(): string
    {
        return 'Online banking (FPX), Malaysian cards and e-wallets, through CHIP.';
    }

    public function isConfigured(): bool
    {
        return filled(config('services.chip.brand_id')) && filled(config('services.chip.api_key'));
    }

    public function supportsCurrency(string $currency): bool
    {
        return strtoupper($currency) === 'MYR';
    }

    public function drivesRenewals(): bool
    {
        return false;
    }

    public function subscribePage(BillingCheckout $checkout, PlanPrice $price, Quote $quote, ?Coupon $coupon, ReturnUrls $urls): HostedPage
    {
        $name = trim(config('app.name').' '.$price->plan->name.' ('.($price->interval === 'year' ? 'yearly' : 'monthly').')');

        return $this->page($checkout, $quote->total, $quote->currency, $name, $urls);
    }

    public function invoicePage(BillingCheckout $checkout, Invoice $invoice, ReturnUrls $urls): HostedPage
    {
        return $this->page($checkout, $invoice->total_minor, $invoice->currency, trim(config('app.name').' invoice '.$invoice->number), $urls);
    }

    public function paymentMethodPage(BillingCheckout $checkout, ReturnUrls $urls): HostedPage
    {
        // Nothing is charged: the card is authorised for 0 and kept as a token.
        return $this->page($checkout, 0, $checkout->currency, config('app.name').' payment method', $urls, capture: false);
    }

    public function chargeInvoice(Invoice $invoice, BillingCustomer $customer): ChargeResult
    {
        if (blank($customer->chip_token)) {
            return new ChargeResult(ChargeResult::FAILED, failureCode: 'no_payment_method', failureMessage: 'No saved card to charge.');
        }

        $purchase = $this->post('/purchases/', $this->purchase(
            $customer,
            $invoice->total_minor,
            $invoice->currency,
            trim(config('app.name').' invoice '.$invoice->number),
            $invoice->id,
        ));

        $id = (string) $purchase['id'];

        try {
            $charged = $this->post("/purchases/{$id}/charge/", ['recurring_token' => (string) $customer->chip_token]);
        } catch (GatewayException $e) {
            if ($e->status >= 400 && $e->status < 500) {
                return new ChargeResult(ChargeResult::FAILED, $id, failureCode: $e->errorCode, failureMessage: $e->getMessage());
            }

            throw $e;
        }

        $status = (string) ($charged['status'] ?? '');

        if (in_array($status, self::PAID, true)) {
            // Paid with the saved token: that token stays the one to charge.
            return new ChargeResult(ChargeResult::SUCCEEDED, $id, $this->purchaseEvent([...$charged, 'is_recurring_token' => false], 'purchase.paid'));
        }

        if (in_array($status, self::DEAD, true)) {
            return new ChargeResult(
                ChargeResult::FAILED,
                $id,
                failureCode: self::failure($charged)['code'],
                failureMessage: self::failure($charged)['message'] ?? 'The saved card was declined.',
            );
        }

        return new ChargeResult(ChargeResult::PENDING, $id);
    }

    /** Zenister invoices plan changes itself; CHIP has nothing to change. */
    public function swap(Subscription $subscription, PlanPrice $to, DateTimeInterface $at): void {}

    public function scheduleSwap(Subscription $subscription, ?PlanPrice $to): array
    {
        return [];
    }

    /** Nothing renews at CHIP, so there is nothing to stop there. */
    public function cancel(Subscription $subscription, bool $atPeriodEnd): void {}

    public function resume(Subscription $subscription): void {}

    /** Zenister applies coupons when it builds the invoice. */
    public function applyCoupon(Subscription $subscription, Coupon $coupon): void {}

    public function refund(Payment $payment, int $amountMinor): int
    {
        $this->post("/purchases/{$payment->gateway_payment_id}/refund/", ['amount' => $amountMinor]);

        return $payment->refunded_minor + $amountMinor;
    }

    public function portalUrl(BillingCustomer $customer, string $returnUrl): ?string
    {
        return null;
    }

    public function checkoutEvents(BillingCheckout $checkout): array
    {
        if (blank($checkout->gateway_reference)) {
            return [];
        }

        $event = $this->purchaseEvent($this->get("/purchases/{$checkout->gateway_reference}/"));

        return $event->kind === GatewayEvent::IGNORED ? [] : [$event];
    }

    public function subscriptionEvent(string $reference): ?GatewayEvent
    {
        return null;
    }

    public function parseWebhook(Request $request): GatewayEvent
    {
        $body = $request->getContent();
        $signature = (string) $request->header('X-Signature', '');

        if (! $this->signedByChip($body, $signature)) {
            throw InvalidWebhook::badSignature();
        }

        $payload = json_decode($body, true);

        if (! is_array($payload) || ! is_string($payload['id'] ?? null)) {
            throw InvalidWebhook::malformed();
        }

        return $this->purchaseEvent($payload, is_string($payload['event_type'] ?? null) ? $payload['event_type'] : null);
    }

    /**
     * Webhooks made in the CHIP dashboard are signed with the key shown
     * there (saved in /admin); the callback of a single purchase is signed
     * with the company key. Either one proves the sender.
     */
    private function signedByChip(string $body, string $signature): bool
    {
        $configured = config('services.chip.webhook_public_key');
        $hasConfigured = is_string($configured) && trim($configured) !== '';

        if ($hasConfigured && ChipSignature::isValid($body, $signature, $configured)) {
            return true;
        }

        if (! $this->isConfigured()) {
            if (! $hasConfigured) {
                throw InvalidWebhook::notConfigured('CHIP');
            }

            return false;
        }

        try {
            $company = $this->companyKey();
        } catch (GatewayException) {
            return false;
        }

        return ChipSignature::isValid($body, $signature, $company);
    }

    /**
     * The key purchase callbacks are signed with. Public, so it may be cached.
     */
    private function companyKey(): string
    {
        return (string) Cache::remember('billing.chip.public_key.'.md5((string) config('services.chip.brand_id')), now()->addDay(), function (): string {
            try {
                $response = $this->client()->get('/public_key/');
            } catch (ConnectionException) {
                throw new GatewayException(self::KEY, 'CHIP could not be reached.');
            }

            if ($response->failed()) {
                throw new GatewayException(self::KEY, 'CHIP did not return its public key.', $response->status());
            }

            // Answered as a JSON string holding the PEM.
            $key = $response->json();

            return is_string($key) ? $key : trim($response->body(), "\" \n\r\t");
        });
    }

    /**
     * Create a purchase and return its hosted page.
     */
    private function page(BillingCheckout $checkout, int $amount, string $currency, string $name, ReturnUrls $urls, bool $capture = true): HostedPage
    {
        $customer = BillingCustomer::for($checkout->team);

        $purchase = $this->post('/purchases/', [
            ...$this->purchase($customer, $amount, $currency, $name, $checkout->id),
            'success_redirect' => $urls->success,
            'failure_redirect' => $urls->cancel,
            'cancel_redirect' => $urls->cancel,
            // Keep the card as a token, so renewals can be charged without the customer.
            'force_recurring' => true,
            'skip_capture' => ! $capture,
        ]);

        if (blank($purchase['checkout_url'] ?? null) || blank($purchase['id'] ?? null)) {
            throw new GatewayException(self::KEY, 'CHIP did not return a payment page.');
        }

        if (filled($purchase['client_id'] ?? null) && $customer->chip_client_id !== $purchase['client_id']) {
            $customer->forceFill(['chip_client_id' => (string) $purchase['client_id']])->save();
        }

        return new HostedPage((string) $purchase['checkout_url'], (string) $purchase['id']);
    }

    /**
     * The body of `POST /purchases/` shared by hosted pages and token charges.
     *
     * @return array<string, mixed>
     */
    private function purchase(BillingCustomer $customer, int $amount, string $currency, string $name, string $reference): array
    {
        $team = $customer->team;
        $owner = $team->owner();

        return [
            'brand_id' => (string) config('services.chip.brand_id'),
            'client' => array_filter([
                'email' => $customer->email ?: $owner?->getAttribute('email'),
                'full_name' => mb_substr((string) ($customer->legal_name ?: $team->name), 0, 128),
            ]),
            'purchase' => [
                'currency' => strtoupper($currency),
                'products' => [['name' => mb_substr($name, 0, 256), 'price' => $amount, 'quantity' => 1]],
            ],
            'reference' => $reference,
            'success_callback' => route('webhooks.billing', ['gateway' => self::KEY]),
            'send_receipt' => false,
            'platform' => 'api',
        ];
    }

    /**
     * Read a purchase object, from a webhook or from the API.
     *
     * @param  array<string, mixed>  $purchase
     */
    private function purchaseEvent(array $purchase, ?string $type = null): GatewayEvent
    {
        $id = (string) ($purchase['id'] ?? '');
        $status = (string) ($purchase['status'] ?? '');

        $kind = match (true) {
            in_array($type, ['purchase.refunded', 'payment.refunded'], true), in_array($status, ['refunded', 'partially_refunded'], true) => GatewayEvent::REFUNDED,
            $type === 'purchase.paid', $type === null && in_array($status, self::PAID, true) => GatewayEvent::PAYMENT_SUCCEEDED,
            $type === 'purchase.preauthorized', $type === null && $status === 'preauthorized' => GatewayEvent::METHOD_SAVED,
            $type === 'purchase.payment_failure', $type === null && in_array($status, self::DEAD, true) => GatewayEvent::PAYMENT_FAILED,
            default => GatewayEvent::IGNORED,
        };

        $type ??= 'purchase.'.$status;
        $total = (int) (Arr::get($purchase, 'payment.amount') ?? Arr::get($purchase, 'purchase.total') ?? 0);
        $paidOn = Arr::get($purchase, 'payment.paid_on');
        $at = is_numeric($paidOn) ? (int) $paidOn : (int) ($purchase['updated_on'] ?? time());
        // A purchase made with force_recurring is itself the token once it went through.
        $token = ($purchase['is_recurring_token'] ?? false) === true ? $id : null;

        $data = match ($kind) {
            GatewayEvent::REFUNDED => [
                'payment_ids' => [$id],
                'refunded_minor' => is_numeric($purchase['refundable_amount'] ?? null)
                    ? max(0, $total - (int) $purchase['refundable_amount'])
                    : $total,
            ],
            GatewayEvent::METHOD_SAVED => [
                'checkout_ref' => $id,
                'token' => $token,
                'method' => self::method($purchase),
            ],
            GatewayEvent::PAYMENT_SUCCEEDED, GatewayEvent::PAYMENT_FAILED => [
                'payment_id' => $id,
                'checkout_ref' => $id,
                'amount_minor' => $total,
                'currency' => strtoupper((string) (Arr::get($purchase, 'payment.currency') ?? Arr::get($purchase, 'purchase.currency') ?? 'MYR')),
                'paid_at' => is_numeric($paidOn) ? (int) $paidOn : null,
                'customer_ref' => is_string($purchase['client_id'] ?? null) ? $purchase['client_id'] : null,
                'method' => self::method($purchase),
                'token' => $kind === GatewayEvent::PAYMENT_SUCCEEDED ? $token : null,
                'refs' => array_filter(['reference' => $purchase['reference'] ?? null]),
                'failure_code' => self::failure($purchase)['code'],
                'failure_message' => self::failure($purchase)['message'],
            ],
            default => [],
        };

        // CHIP sends no event id: the same news about the same purchase is the same event.
        return new GatewayEvent(self::KEY, "{$type}:{$id}:{$status}", $type, $kind, $at, $data, [
            'id' => $id,
            'event_type' => $type,
            'status' => $status,
            'reference' => $purchase['reference'] ?? null,
            'total' => $total,
            'payment_method' => Arr::get($purchase, 'transaction_data.payment_method'),
            'is_recurring_token' => (bool) ($purchase['is_recurring_token'] ?? false),
        ]);
    }

    /**
     * How a purchase was paid, reduced to what may be shown.
     *
     * @param  array<string, mixed>  $purchase
     * @return array{type: string, brand: string|null, last_four: string|null, expires: string|null}|null
     */
    private static function method(array $purchase): ?array
    {
        $method = Arr::get($purchase, 'transaction_data.payment_method');

        if (! is_string($method) || $method === '') {
            return null;
        }

        $method = strtolower($method);
        $extra = (array) Arr::get($purchase, 'transaction_data.extra', []);
        $digits = preg_replace('/\D/', '', (string) ($extra['masked_pan'] ?? '')) ?? '';
        $month = $extra['expiry_month'] ?? null;
        $year = $extra['expiry_year'] ?? null;

        return [
            'type' => match (true) {
                in_array($method, self::CARDS, true) => 'card',
                str_starts_with($method, 'fpx') => 'fpx',
                default => 'ewallet',
            },
            'brand' => $method,
            'last_four' => strlen($digits) >= 4 ? substr($digits, -4) : null,
            'expires' => is_numeric($month) && is_numeric($year) ? sprintf('%02d/%d', $month, (int) $year < 100 ? 2000 + (int) $year : $year) : null,
        ];
    }

    /**
     * Why the last attempt on a purchase failed, if CHIP said.
     *
     * @param  array<string, mixed>  $purchase
     * @return array{code: string|null, message: string|null}
     */
    private static function failure(array $purchase): array
    {
        $attempt = Arr::last((array) Arr::get($purchase, 'transaction_data.attempts', []));
        $error = is_array($attempt) ? ($attempt['error'] ?? null) : null;

        return [
            'code' => is_array($error) && is_scalar($error['code'] ?? null) ? (string) $error['code'] : null,
            'message' => is_array($error) && is_string($error['message'] ?? null) ? mb_substr($error['message'], 0, 300) : null,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function get(string $path): array
    {
        return $this->send('get', $path);
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private function post(string $path, array $data = []): array
    {
        return $this->send('post', $path, $data);
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private function send(string $method, string $path, array $data = []): array
    {
        try {
            /** @var Response $response */
            $response = $this->client()->{$method}($path, $data);
        } catch (ConnectionException) {
            throw new GatewayException(self::KEY, 'CHIP could not be reached.');
        }

        if ($response->failed()) {
            // CHIP answers errors as {"__all__": [{"message": "...", "code": "..."}]} or {"field": [...]}.
            $first = null;

            foreach ((array) $response->json() as $errors) {
                foreach ((array) $errors as $error) {
                    if (is_array($error) && is_string($error['message'] ?? null)) {
                        $first = $error;

                        break 2;
                    }
                }
            }

            throw new GatewayException(
                self::KEY,
                $first === null ? 'CHIP refused the request.' : (string) $first['message'],
                $response->status(),
                $first !== null && is_scalar($first['code'] ?? null) ? (string) $first['code'] : null,
            );
        }

        return (array) $response->json();
    }

    private function client(): PendingRequest
    {
        return Http::baseUrl((string) config('billing.chip.base_url'))
            ->withToken((string) config('services.chip.api_key'))
            ->asJson()
            ->acceptJson()
            ->connectTimeout(5)
            ->timeout(25);
    }
}
