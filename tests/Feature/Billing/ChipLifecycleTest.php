<?php

use App\Billing\Subscriptions;
use App\Entitlements\Entitlements;
use App\Entitlements\Limit;
use App\Enums\InvoiceStatus;
use App\Enums\PaymentStatus;
use App\Enums\SubscriptionStatus;
use App\Models\BillingCheckout;
use App\Models\BillingCustomer;
use App\Models\BillingEvent;
use App\Models\Invoice;
use App\Models\Payment;
use App\Models\Subscription;
use App\Notifications\Billing\PaymentFailedNotification;
use App\Notifications\Billing\ReceiptNotification;
use App\Notifications\Billing\SubscriptionCancelledNotification;
use App\Notifications\Billing\TrialEndingNotification;
use Carbon\CarbonImmutable;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Tests\Feature\Billing\BillingWorld;

/*
| CHIP only takes payments, so Zenister runs the subscription itself: it
| writes the invoices and charges the saved card when `billing:run` finds a
| period that ended. Every CHIP call here is faked.
*/

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2026-06-01 09:00:00'));

    BillingWorld::boot();
    Notification::fake();

    $this->plans = BillingWorld::plans();
    [$this->owner, $this->team] = BillingWorld::owner();

    $this->price = fn (string $key) => $this->plans['prices'][$key];
    $this->current = fn (): ?Subscription => app(Subscriptions::class)->current($this->team);
    $this->channels = fn (): ?int => tap(app(Entitlements::class), fn (Entitlements $entitlements) => $entitlements->flush())->for($this->team->fresh())->limit(Limit::Channels);
    $this->billing = fn (string $path): string => "/settings/workspaces/{$this->team->slug}/billing/{$path}";
    $this->customer = fn (): BillingCustomer => BillingCustomer::for($this->team)->refresh();

    // Every purchase CHIP is asked to create gets the next id: pur_1, pur_2, ...
    $this->purchases = 0;
    BillingWorld::stub('POST', '*/api/v1/purchases/', function (Request $request) {
        $id = 'pur_'.(++$this->purchases);

        return ['id' => $id, 'status' => 'created', 'client_id' => 'client-1', 'checkout_url' => "https://gate.chip-in.asia/p/{$id}/"];
    });

    // How the next token charge ends: "paid", "error" or "pending_charge".
    $this->charges = function (string $status): void {
        BillingWorld::stub('POST', '*/api/v1/purchases/*/charge/', function (Request $request) use ($status) {
            $id = explode('/', (string) parse_url($request->url(), PHP_URL_PATH))[4];
            $amount = (int) Http::recorded()->map(fn (array $pair) => $pair[0])
                ->last(fn (Request $sent) => str_ends_with($sent->url(), '/purchases/'))['purchase']['products'][0]['price'];

            return BillingWorld::chipPurchase($id, $status, $amount, ['is_recurring_token' => false, 'recurring_token' => $request['recurring_token']]);
        });
    };

    // The amount CHIP was asked to take in the last purchase it was asked to create.
    $this->asked = fn (): int => (int) Http::recorded()->map(fn (array $pair) => $pair[0])
        ->last(fn (Request $sent) => str_ends_with($sent->url(), '/purchases/'))['purchase']['products'][0]['price'];

    // Go to CHIP's page for a price, pay there, and let CHIP tell us.
    $this->subscribe = function (string $key = 'pro.MYR.month', array $input = [], array $purchase = []): Subscription {
        $this->actingAs($this->owner)
            ->post(($this->billing)('subscribe'), ['price_id' => ($this->price)($key)->id, 'gateway' => 'chip', ...$input], ['X-Inertia' => 'true'])
            ->assertStatus(409);

        $checkout = BillingCheckout::query()->latest()->orderByDesc('id')->where('status', BillingCheckout::PENDING)->firstOrFail();

        BillingWorld::chip(BillingWorld::chipPurchase((string) $checkout->gateway_reference, 'paid', $checkout->amount_minor, $purchase))->assertOk();

        return ($this->current)();
    };

    $this->run = fn () => $this->artisan('billing:run')->assertSuccessful();
});

it('runs the whole cycle: sign up, trial, pay, upgrade, renewal, failed payment, dunning, cancel', function () {
    // Sign up: free.
    expect(($this->current)()->plan->key)->toBe('free')->and(($this->channels)())->toBe(3);

    // Trial.
    $this->actingAs($this->owner)
        ->post(($this->billing)('subscribe'), ['price_id' => ($this->price)('pro.MYR.month')->id, 'trial' => true])
        ->assertRedirect();

    expect(($this->current)()->status)->toBe(SubscriptionStatus::Trialing)
        ->and(($this->channels)())->toBe(10)
        ->and(BillingWorld::sent())->toBe([]);

    // Pay, five days into the trial.
    $this->travel(5)->days();

    $this->actingAs($this->owner)
        ->post(($this->billing)('subscribe'), ['price_id' => ($this->price)('pro.MYR.month')->id, 'gateway' => 'chip'], ['X-Inertia' => 'true'])
        ->assertStatus(409)
        ->assertHeader('X-Inertia-Location', 'https://gate.chip-in.asia/p/pur_1/');

    Http::assertSent(fn (Request $request) => $request->url() === 'https://gate.chip-in.asia/api/v1/purchases/'
        && $request->hasHeader('Authorization', 'Bearer chip-test-key')
        && $request['brand_id'] === 'brand-123'
        && $request['purchase']['currency'] === 'MYR'
        && $request['purchase']['products'][0]['price'] === 4900
        && $request['force_recurring'] === true
        && $request['skip_capture'] === false
        && $request['success_callback'] === url('/webhooks/chip')
        && str_contains($request['success_redirect'], '/billing/back/'));

    // Nothing is theirs until CHIP says the money arrived.
    $draft = Invoice::query()->firstOrFail();

    expect(($this->current)()->status)->toBe(SubscriptionStatus::Trialing)
        ->and($draft->status)->toBe(InvoiceStatus::Draft)
        ->and($draft->number)->toBeNull()
        ->and(Payment::query()->where('gateway_payment_id', 'pur_1')->value('status'))->toBe(PaymentStatus::Pending);

    BillingWorld::chip(BillingWorld::chipPurchase('pur_1', 'paid', 4900))->assertOk();

    $subscription = ($this->current)();
    $start = now();

    expect($subscription->status)->toBe(SubscriptionStatus::Active)
        ->and($subscription->gateway)->toBe('chip')
        ->and($subscription->plan->key)->toBe('pro')
        ->and($subscription->current_period_start->equalTo($start))->toBeTrue()
        ->and($subscription->current_period_end->equalTo($start->addMonthNoOverflow()))->toBeTrue()
        ->and($this->team->subscriptions()->live()->count())->toBe(1);

    $invoice = $draft->fresh();

    expect($invoice->number)->toBe('ZN-2026-000001')
        ->and($invoice->status)->toBe(InvoiceStatus::Paid)
        ->and($invoice->subscription_id)->toBe($subscription->id)
        ->and($invoice->period_end->equalTo($subscription->current_period_end))->toBeTrue()
        ->and($invoice->billing_snapshot['buyer']['name'])->toBe($this->team->name)
        ->and(Payment::query()->where('gateway_payment_id', 'pur_1')->value('status'))->toBe(PaymentStatus::Succeeded)
        ->and(BillingCheckout::query()->value('status'))->toBe(BillingCheckout::COMPLETED);

    // The card is kept as a token (encrypted at rest) and only ever shown as brand and last four.
    $customer = ($this->customer)();

    expect($customer->chip_token)->toBe('pur_1')
        ->and($customer->getRawOriginal('chip_token'))->not->toContain('pur_1')
        ->and($customer->paymentMethod())->toMatchArray(['gateway' => 'chip', 'type' => 'card', 'brand' => 'visa', 'last_four' => '1111', 'expires' => '12/2030']);

    Notification::assertSentTo($this->owner, ReceiptNotification::class, fn (ReceiptNotification $receipt) => $receipt->invoice->is($invoice));

    // Upgrade ten days in: 20 of 30 days are left, so two thirds of the difference.
    $this->travel(10)->days();
    ($this->charges)('paid');

    $this->actingAs($this->owner)
        ->post(($this->billing)('subscribe'), ['price_id' => ($this->price)('team.MYR.month')->id])
        ->assertRedirect()
        ->assertSessionHasNoErrors();

    // 9900 x 2/3 = 6600, less 4900 x 2/3 = 3267 (rounded): 3333.
    expect(($this->asked)())->toBe(3333);

    Http::assertSent(fn (Request $request) => str_ends_with($request->url(), '/purchases/pur_2/charge/') && $request['recurring_token'] === 'pur_1');

    $upgraded = ($this->current)();
    $proration = Invoice::query()->where('kind', Invoice::KIND_PRORATION)->firstOrFail();

    expect($upgraded->plan->key)->toBe('team')
        ->and($upgraded->current_period_end->equalTo($subscription->current_period_end))->toBeTrue()
        ->and(($this->channels)())->toBe(30)
        ->and($proration->status)->toBe(InvoiceStatus::Paid)
        ->and($proration->number)->toBe('ZN-2026-000002')
        ->and($proration->total_minor)->toBe(3333)
        ->and(($this->customer)()->chip_token)->toBe('pur_1');

    // Renewal: nothing comes from CHIP. The scheduler finds the period over and charges the card.
    $this->travelTo($subscription->current_period_end->subMinute());
    ($this->run)();

    expect(Invoice::query()->count())->toBe(2);

    $this->travelTo($subscription->current_period_end->addMinute());
    ($this->run)();

    $renewed = ($this->current)();
    $renewal = Invoice::query()->where('kind', Invoice::KIND_RENEWAL)->firstOrFail();

    expect(($this->asked)())->toBe(9900)
        ->and($renewal->status)->toBe(InvoiceStatus::Paid)
        ->and($renewal->number)->toBe('ZN-2026-000003')
        ->and($renewal->period_start->equalTo($subscription->current_period_end))->toBeTrue()
        ->and($renewed->status)->toBe(SubscriptionStatus::Active)
        ->and($renewed->current_period_start->equalTo($subscription->current_period_end))->toBeTrue()
        ->and($renewed->current_period_end->equalTo($subscription->current_period_end->addMonthNoOverflow()))->toBeTrue();

    Notification::assertSentToTimes($this->owner, ReceiptNotification::class, 3);

    // Running again changes nothing: one invoice per period.
    ($this->run)();
    expect(Invoice::query()->count())->toBe(3);

    // The next renewal is declined: past due, plan kept, owner told.
    ($this->charges)('error');
    $this->travelTo($renewed->current_period_end->addMinute());
    ($this->run)();

    $pastDue = ($this->current)();
    $open = Invoice::query()->where('status', InvoiceStatus::Open->value)->firstOrFail();

    expect($pastDue->status)->toBe(SubscriptionStatus::PastDue)
        ->and($pastDue->current_period_end->equalTo($renewed->current_period_end))->toBeTrue()
        ->and($pastDue->grace_ends_at->equalTo(now()->addDays(7)))->toBeTrue()
        ->and($open->number)->toBe('ZN-2026-000004')
        ->and(($this->channels)())->toBe(30)
        ->and(Payment::query()->where('invoice_id', $open->id)->value('status'))->toBe(PaymentStatus::Failed)
        ->and(Payment::query()->where('invoice_id', $open->id)->value('failure_message'))->toBe('Insufficient funds');

    Notification::assertSentToTimes($this->owner, PaymentFailedNotification::class, 1);

    // Dunning, day 1: declined again.
    $this->travel(1)->days();
    ($this->run)();

    expect(($this->current)()->dunning_step)->toBe(1)
        ->and(Invoice::query()->count())->toBe(4);
    Notification::assertSentToTimes($this->owner, PaymentFailedNotification::class, 2);

    // Between retries nothing is charged.
    $this->travel(1)->days();
    $before = $this->purchases;
    ($this->run)();
    expect($this->purchases)->toBe($before);

    // Dunning, day 3: it goes through. The period the invoice was for is the one they get.
    ($this->charges)('paid');
    $this->travel(1)->days();
    ($this->run)();

    $recovered = ($this->current)();

    expect($recovered->status)->toBe(SubscriptionStatus::Active)
        ->and($recovered->grace_ends_at)->toBeNull()
        ->and($recovered->dunning_step)->toBe(0)
        ->and($recovered->current_period_start->equalTo($renewed->current_period_end))->toBeTrue()
        ->and($recovered->current_period_end->equalTo($renewed->current_period_end->addMonthNoOverflow()))->toBeTrue()
        ->and($open->fresh()->status)->toBe(InvoiceStatus::Paid);

    Notification::assertSentToTimes($this->owner, PaymentFailedNotification::class, 2);
    Notification::assertSentToTimes($this->owner, ReceiptNotification::class, 4);

    // Cancel: kept until the period ends, then free. Nothing more is charged.
    $this->actingAs($this->owner)->post(($this->billing)('cancel'))->assertRedirect()->assertSessionHasNoErrors();

    expect(($this->current)()->cancel_at_period_end)->toBeTrue()
        ->and(($this->channels)())->toBe(30);

    $before = $this->purchases;
    $this->travelTo($recovered->current_period_end->addMinute());
    ($this->run)();

    expect($recovered->fresh()->status)->toBe(SubscriptionStatus::Canceled)
        ->and(($this->current)()->plan->key)->toBe('free')
        ->and(($this->channels)())->toBe(3)
        ->and($this->purchases)->toBe($before)
        ->and(Invoice::query()->count())->toBe(4);

    Notification::assertSentTo($this->owner, SubscriptionCancelledNotification::class, fn ($notification) => $notification->reason === SubscriptionCancelledNotification::ENDED);
});

it('ends the plan when every retry failed and the grace period is over', function () {
    $subscription = ($this->subscribe)();

    ($this->charges)('error');

    $failedAt = $subscription->current_period_end->addMinute();
    $this->travelTo($failedAt);
    ($this->run)();

    foreach ([1, 3, 5] as $step => $day) {
        $this->travelTo($failedAt->addDays($day));
        ($this->run)();

        expect(($this->current)()->status)->toBe(SubscriptionStatus::PastDue)
            ->and(($this->current)()->dunning_step)->toBe($step + 1);
    }

    // First failure plus three retries.
    Notification::assertSentToTimes($this->owner, PaymentFailedNotification::class, 4);
    expect(Payment::query()->where('status', PaymentStatus::Failed->value)->count())->toBe(4);

    $this->travelTo($failedAt->addDays(6));
    ($this->run)();
    expect(($this->current)()->status)->toBe(SubscriptionStatus::PastDue);

    $this->travelTo($failedAt->addDays(7));
    ($this->run)();

    expect($subscription->fresh()->status)->toBe(SubscriptionStatus::Expired)
        ->and(($this->current)()->plan->key)->toBe('free')
        ->and(($this->channels)())->toBe(3)
        // Issued, never paid: it keeps its number.
        ->and(Invoice::query()->where('kind', Invoice::KIND_RENEWAL)->value('status'))->toBe(InvoiceStatus::Uncollectible)
        ->and(Invoice::query()->where('kind', Invoice::KIND_RENEWAL)->value('number'))->toBe('ZN-2026-000002');

    Notification::assertSentTo($this->owner, SubscriptionCancelledNotification::class, fn ($notification) => $notification->reason === SubscriptionCancelledNotification::UNPAID);

    // Over is over: nothing more is tried.
    $before = $this->purchases;
    $this->travel(30)->days();
    ($this->run)();
    expect($this->purchases)->toBe($before);
});

it('asks for payment by hand when the last payment left no card to charge', function () {
    // FPX: paid, but CHIP has no token to give.
    $subscription = ($this->subscribe)('pro.MYR.month', [], [
        'is_recurring_token' => false,
        'transaction_data' => ['payment_method' => 'fpx', 'extra' => ['masked_pan' => null, 'expiry_month' => null, 'expiry_year' => null]],
    ]);

    expect(($this->customer)()->chip_token)->toBeNull()
        ->and(($this->customer)()->paymentMethod())->toMatchArray(['type' => 'fpx', 'last_four' => null]);

    $before = $this->purchases;
    $this->travelTo($subscription->current_period_end->addMinute());
    ($this->run)();

    // No charge was tried; the owner gets the email with the way to pay.
    expect(($this->current)()->status)->toBe(SubscriptionStatus::PastDue)
        ->and($this->purchases)->toBe($before);
    Notification::assertSentToTimes($this->owner, PaymentFailedNotification::class, 1);

    // "Pay now" opens CHIP's page for that invoice.
    $this->actingAs($this->owner)
        ->post(($this->billing)('pay'), [], ['X-Inertia' => 'true'])
        ->assertStatus(409)
        ->assertHeader('X-Inertia-Location', 'https://gate.chip-in.asia/p/pur_2/');

    expect(($this->asked)())->toBe(4900);

    BillingWorld::chip(BillingWorld::chipPurchase('pur_2', 'paid', 4900))->assertOk();

    $paid = ($this->current)();

    expect($paid->status)->toBe(SubscriptionStatus::Active)
        ->and($paid->current_period_end->equalTo($subscription->current_period_end->addMonthNoOverflow()))->toBeTrue()
        ->and(Invoice::query()->where('kind', Invoice::KIND_RENEWAL)->value('status'))->toBe(InvoiceStatus::Paid)
        // This time a card was used: it is kept for the next renewal.
        ->and(($this->customer)()->chip_token)->toBe('pur_2');
});

it('sends the owner to pay an upgrade when no card is saved', function () {
    $subscription = ($this->subscribe)('pro.MYR.month', [], ['is_recurring_token' => false, 'transaction_data' => ['payment_method' => 'fpx']]);

    $this->travel(15)->days();

    $this->actingAs($this->owner)
        ->post(($this->billing)('subscribe'), ['price_id' => ($this->price)('team.MYR.month')->id], ['X-Inertia' => 'true'])
        ->assertStatus(409);

    // Still Pro until the difference is paid.
    expect(($this->current)()->plan->key)->toBe('pro')
        ->and(($this->asked)())->toBe(2500);

    BillingWorld::chip(BillingWorld::chipPurchase('pur_2', 'paid', 2500))->assertOk();

    expect(($this->current)()->plan->key)->toBe('team')
        ->and(($this->current)()->current_period_end->equalTo($subscription->current_period_end))->toBeTrue();
});

it('does not change the plan when the saved card is declined on upgrade', function () {
    ($this->subscribe)();

    $this->travel(15)->days();
    ($this->charges)('error');

    $this->actingAs($this->owner)
        ->post(($this->billing)('subscribe'), ['price_id' => ($this->price)('team.MYR.month')->id])
        ->assertSessionHasErrors('billing');

    expect(($this->current)()->plan->key)->toBe('pro')
        ->and(($this->current)()->status)->toBe(SubscriptionStatus::Active)
        ->and(Invoice::query()->where('kind', Invoice::KIND_PRORATION)->value('status'))->toBe(InvoiceStatus::Void);
});

it('moves to the smaller plan when the period ends, and bills its price', function () {
    $subscription = ($this->subscribe)('team.MYR.month');

    $this->actingAs($this->owner)
        ->post(($this->billing)('subscribe'), ['price_id' => ($this->price)('pro.MYR.month')->id])
        ->assertSessionHasNoErrors();

    $pending = ($this->current)();

    expect($pending->plan->key)->toBe('team')
        ->and($pending->pending_plan_price_id)->toBe(($this->price)('pro.MYR.month')->id)
        ->and(($this->channels)())->toBe(30)
        ->and($this->purchases)->toBe(1);

    ($this->charges)('paid');
    $this->travelTo($subscription->current_period_end->addMinute());
    ($this->run)();

    expect(($this->current)()->plan->key)->toBe('pro')
        ->and(($this->current)()->pending_plan_price_id)->toBeNull()
        ->and(($this->asked)())->toBe(4900)
        ->and(($this->channels)())->toBe(10);
});

it('keeps the plan when the owner calls a downgrade off', function () {
    ($this->subscribe)('team.MYR.month');

    $this->actingAs($this->owner)->post(($this->billing)('subscribe'), ['price_id' => ($this->price)('pro.MYR.month')->id]);
    $this->actingAs($this->owner)->delete(($this->billing)('change'))->assertSessionHasNoErrors();

    expect(($this->current)()->pending_plan_price_id)->toBeNull()
        ->and(($this->current)()->plan->key)->toBe('team');
});

it('resumes a cancelled plan before it ends', function () {
    $subscription = ($this->subscribe)();

    $this->actingAs($this->owner)->post(($this->billing)('cancel'));
    $this->actingAs($this->owner)->post(($this->billing)('resume'))->assertSessionHasNoErrors();

    expect(($this->current)()->cancel_at_period_end)->toBeFalse();

    ($this->charges)('paid');
    $this->travelTo($subscription->current_period_end->addMinute());
    ($this->run)();

    expect(($this->current)()->status)->toBe(SubscriptionStatus::Active)
        ->and(($this->current)()->plan->key)->toBe('pro')
        ->and(Invoice::query()->where('kind', Invoice::KIND_RENEWAL)->count())->toBe(1);
});

it('adds SST for customers in Malaysia and shows it on the invoice', function () {
    config(['billing.tax.rate' => '8', 'billing.business.name' => 'Zenister Sdn Bhd', 'billing.business.tax_no' => 'W10-1234-56789012']);

    $subscription = ($this->subscribe)();

    $invoice = Invoice::query()->firstOrFail();

    expect(($this->asked)())->toBe(5292)
        ->and($invoice->subtotal_minor)->toBe(4900)
        ->and($invoice->tax_minor)->toBe(392)
        ->and($invoice->total_minor)->toBe(5292)
        ->and($invoice->tax_rate)->toBe('8.00')
        ->and($invoice->billing_snapshot['seller']['tax_no'])->toBe('W10-1234-56789012');

    // The renewal carries it too.
    ($this->charges)('paid');
    $this->travelTo($subscription->current_period_end->addMinute());
    ($this->run)();

    expect(($this->asked)())->toBe(5292);

    $this->actingAs($this->owner)
        ->get(($this->billing)("invoices/{$invoice->id}"))
        ->assertOk()
        ->assertSee('ZN-2026-000001')
        ->assertSee('Zenister Sdn Bhd')
        ->assertSee('SST 8%')
        ->assertSee('RM 3.92')
        ->assertSee('RM 52.92');
});

describe('replayed and out-of-order events', function () {
    it('applies a repeated webhook once', function () {
        ($this->subscribe)();

        BillingWorld::chip(BillingWorld::chipPurchase('pur_1', 'paid', 4900))->assertOk();
        BillingWorld::chip(BillingWorld::chipPurchase('pur_1', 'paid', 4900))->assertOk();

        expect(BillingEvent::query()->where('gateway', 'chip')->count())->toBe(1)
            ->and(BillingEvent::query()->value('attempts'))->toBe(1)
            ->and(Subscription::query()->where('gateway', 'chip')->count())->toBe(1)
            ->and(Invoice::query()->count())->toBe(1)
            ->and(Payment::query()->count())->toBe(1);

        Notification::assertSentToTimes($this->owner, ReceiptNotification::class, 1);
    });

    it('lets a payment through after a failed try on the same page', function () {
        $this->actingAs($this->owner)->post(($this->billing)('subscribe'), ['price_id' => ($this->price)('pro.MYR.month')->id, 'gateway' => 'chip'], ['X-Inertia' => 'true'])->assertStatus(409);

        // A declined card on CHIP's page: nothing changes, the page is still open.
        BillingWorld::chip(BillingWorld::chipPurchase('pur_1', 'error', 4900))->assertOk();

        expect(($this->current)()->plan->key)->toBe('free')
            ->and(Payment::query()->value('status'))->toBe(PaymentStatus::Failed)
            ->and(BillingCheckout::query()->value('status'))->toBe(BillingCheckout::PENDING);
        Notification::assertNothingSent();

        BillingWorld::chip(BillingWorld::chipPurchase('pur_1', 'paid', 4900))->assertOk();

        expect(($this->current)()->plan->key)->toBe('pro')
            ->and(Payment::query()->count())->toBe(1)
            ->and(Payment::query()->value('status'))->toBe(PaymentStatus::Succeeded);
    });

    it('ignores a failure that arrives after the payment', function () {
        ($this->subscribe)();

        BillingWorld::chip(BillingWorld::chipPurchase('pur_1', 'error', 4900))->assertOk();

        expect(($this->current)()->status)->toBe(SubscriptionStatus::Active)
            ->and(Payment::query()->value('status'))->toBe(PaymentStatus::Succeeded)
            ->and(Invoice::query()->value('status'))->toBe(InvoiceStatus::Paid);
    });

    it('confirms on the way back when the owner is faster than the webhook', function () {
        $this->actingAs($this->owner)->post(($this->billing)('subscribe'), ['price_id' => ($this->price)('pro.MYR.month')->id, 'gateway' => 'chip'], ['X-Inertia' => 'true'])->assertStatus(409);

        $checkout = BillingCheckout::query()->firstOrFail();

        BillingWorld::stub('GET', '*/api/v1/purchases/pur_1/', BillingWorld::chipPurchase('pur_1', 'paid', 4900, ['event_type' => null]));

        $this->actingAs($this->owner)
            ->get(($this->billing)("back/{$checkout->id}?state=success"))
            ->assertRedirect(route('billing.show', ['team' => $this->team->slug]));

        expect(($this->current)()->plan->key)->toBe('pro');

        // Then the webhook says the same thing.
        BillingWorld::chip(BillingWorld::chipPurchase('pur_1', 'paid', 4900))->assertOk();

        expect(Subscription::query()->where('gateway', 'chip')->count())->toBe(1)
            ->and(Invoice::query()->count())->toBe(1);
        Notification::assertSentToTimes($this->owner, ReceiptNotification::class, 1);
    });

    it('shows "confirming" while neither the gateway nor the webhook has said anything', function () {
        $this->actingAs($this->owner)->post(($this->billing)('subscribe'), ['price_id' => ($this->price)('pro.MYR.month')->id, 'gateway' => 'chip'], ['X-Inertia' => 'true'])->assertStatus(409);

        $checkout = BillingCheckout::query()->firstOrFail();

        BillingWorld::stub('GET', '*/api/v1/purchases/pur_1/', BillingWorld::chipPurchase('pur_1', 'created', 4900, ['event_type' => null]));

        $this->actingAs($this->owner)
            ->get(($this->billing)("back/{$checkout->id}?state=success"))
            ->assertRedirect(route('billing.show', ['team' => $this->team->slug, 'checkout' => $checkout->id]));

        expect(($this->current)()->plan->key)->toBe('free');
    });

    it('takes a late webhook for a renewal charge that was still pending', function () {
        $subscription = ($this->subscribe)();

        ($this->charges)('pending_charge');
        $this->travelTo($subscription->current_period_end->addMinute());
        ($this->run)();

        // Not known yet: still active, the invoice open, and no second charge on the next run.
        expect(($this->current)()->status)->toBe(SubscriptionStatus::Active)
            ->and(Invoice::query()->where('kind', Invoice::KIND_RENEWAL)->value('status'))->toBe(InvoiceStatus::Open)
            ->and(Payment::query()->where('gateway_payment_id', 'pur_2')->value('status'))->toBe(PaymentStatus::Pending);

        $this->travel(10)->minutes();
        ($this->run)();
        expect($this->purchases)->toBe(2);

        BillingWorld::chip(BillingWorld::chipPurchase('pur_2', 'paid', 4900, ['is_recurring_token' => false]))->assertOk();

        expect(($this->current)()->status)->toBe(SubscriptionStatus::Active)
            ->and(($this->current)()->current_period_end->equalTo($subscription->current_period_end->addMonthNoOverflow()))->toBeTrue()
            ->and(($this->customer)()->chip_token)->toBe('pur_1');
    });

    it('treats a renewal charge that never got an answer as failed after an hour', function () {
        $subscription = ($this->subscribe)();

        ($this->charges)('pending_charge');
        $this->travelTo($subscription->current_period_end->addMinute());
        ($this->run)();

        $this->travel(61)->minutes();
        ($this->run)();

        expect(($this->current)()->status)->toBe(SubscriptionStatus::PastDue);
        Notification::assertSentToTimes($this->owner, PaymentFailedNotification::class, 1);
    });
});

it('closes a checkout nobody finished, without using up an invoice number', function () {
    $this->actingAs($this->owner)->post(($this->billing)('subscribe'), ['price_id' => ($this->price)('pro.MYR.month')->id, 'gateway' => 'chip'], ['X-Inertia' => 'true'])->assertStatus(409);

    BillingWorld::stub('GET', '*/api/v1/purchases/pur_1/', BillingWorld::chipPurchase('pur_1', 'created', 4900, ['event_type' => null]));

    $this->travel(25)->hours();
    ($this->run)();

    expect(BillingCheckout::query()->value('status'))->toBe(BillingCheckout::EXPIRED)
        ->and(Invoice::query()->value('status'))->toBe(InvoiceStatus::Void)
        ->and(Invoice::query()->value('number'))->toBeNull()
        ->and(($this->current)()->plan->key)->toBe('free');

    // The next real invoice is number one.
    ($this->subscribe)();

    expect(Invoice::query()->whereNotNull('number')->value('number'))->toBe('ZN-2026-000001');
});

it('saves a new card without charging anything', function () {
    ($this->subscribe)();

    $this->actingAs($this->owner)
        ->post(($this->billing)('payment-method'), [], ['X-Inertia' => 'true'])
        ->assertStatus(409)
        ->assertHeader('X-Inertia-Location', 'https://gate.chip-in.asia/p/pur_2/');

    Http::assertSent(fn (Request $request) => str_ends_with($request->url(), '/purchases/')
        && $request['skip_capture'] === true
        && $request['force_recurring'] === true
        && $request['purchase']['products'][0]['price'] === 0);

    BillingWorld::chip(BillingWorld::chipPurchase('pur_2', 'preauthorized', 0, [
        'transaction_data' => ['payment_method' => 'mastercard', 'extra' => ['masked_pan' => '555555******4444', 'expiry_month' => 3, 'expiry_year' => 2031]],
    ]))->assertOk();

    expect(($this->customer)()->chip_token)->toBe('pur_2')
        ->and(($this->customer)()->paymentMethod())->toMatchArray(['brand' => 'mastercard', 'last_four' => '4444', 'expires' => '03/2031'])
        ->and(Invoice::query()->count())->toBe(1)
        ->and(BillingCheckout::query()->where('kind', BillingCheckout::KIND_PAYMENT_METHOD)->value('status'))->toBe(BillingCheckout::COMPLETED);
});

it('refunds through CHIP', function () {
    ($this->subscribe)();

    BillingWorld::stub('POST', '*/api/v1/purchases/pur_1/refund/', BillingWorld::chipPurchase('pur_1', 'refunded', 4900));

    $payment = Payment::query()->firstOrFail();

    $this->actingAs(superadmin());
    app(Subscriptions::class)->asAdmin(fn (Subscriptions $subscriptions) => $subscriptions->refund($payment, 4900, 'Asked within a day'));

    Http::assertSent(fn (Request $request) => str_ends_with($request->url(), '/purchases/pur_1/refund/') && $request['amount'] === 4900);

    expect($payment->fresh()->status)->toBe(PaymentStatus::Refunded)
        ->and(Invoice::query()->value('status'))->toBe(InvoiceStatus::Refunded)
        // A refund is money back, not a cancellation.
        ->and(($this->current)()->status)->toBe(SubscriptionStatus::Active);
});

describe('trials and plans given by an admin', function () {
    it('reminds once before a trial ends, then moves the workspace to the free plan', function () {
        $this->actingAs($this->owner)->post(($this->billing)('subscribe'), ['price_id' => ($this->price)('pro.MYR.month')->id, 'trial' => true]);

        $trial = ($this->current)();

        $this->travel(10)->days();
        ($this->run)();
        Notification::assertNothingSent();

        // Three days before the end.
        $this->travel(1)->days();
        ($this->run)();
        ($this->run)();
        Notification::assertSentToTimes($this->owner, TrialEndingNotification::class, 1);

        $this->travelTo($trial->trial_ends_at->addMinute());
        ($this->run)();

        expect($trial->fresh()->status)->toBe(SubscriptionStatus::Expired)
            ->and(($this->current)()->plan->key)->toBe('free')
            ->and(($this->channels)())->toBe(3)
            ->and(BillingWorld::sent())->toBe([]);

        Notification::assertSentTo($this->owner, SubscriptionCancelledNotification::class, fn ($notification) => $notification->reason === SubscriptionCancelledNotification::TRIAL_ENDED);
    });

    it('gives a workspace one trial only', function () {
        $this->actingAs($this->owner)->post(($this->billing)('subscribe'), ['price_id' => ($this->price)('pro.MYR.month')->id, 'trial' => true]);
        $this->actingAs($this->owner)->post(($this->billing)('cancel'))->assertSessionHasNoErrors();

        expect(($this->current)()->plan->key)->toBe('free');

        $this->actingAs($this->owner)
            ->post(($this->billing)('subscribe'), ['price_id' => ($this->price)('pro.MYR.month')->id, 'trial' => true])
            ->assertSessionHasErrors('billing');

        expect(($this->current)()->plan->key)->toBe('free');
    });

    it('ends a plan given until a date, and keeps one given for good', function () {
        $this->actingAs(superadmin());

        $granted = app(Subscriptions::class)->asAdmin(fn (Subscriptions $subscriptions) => $subscriptions->grant($this->team, $this->plans['team'], now()->addDays(30), 'Conference prize'));

        expect($granted->gateway)->toBe('manual')
            ->and(($this->channels)())->toBe(30)
            ->and(auditEntry('billing.subscription.granted')->actor_type->value)->toBe('admin');

        $this->travel(29)->days();
        ($this->run)();
        expect(($this->current)()->plan->key)->toBe('team');

        $this->travel(2)->days();
        ($this->run)();
        expect(($this->current)()->plan->key)->toBe('free');

        // The free plan itself has no end, and is never "ended".
        $this->travel(400)->days();
        ($this->run)();
        expect(($this->current)()->plan->key)->toBe('free')
            ->and($this->team->subscriptions()->live()->count())->toBe(1);
    });

    it('stops charging at CHIP when an admin gives a plan to a paying workspace', function () {
        $subscription = ($this->subscribe)();

        $this->actingAs(superadmin());
        app(Subscriptions::class)->asAdmin(fn (Subscriptions $subscriptions) => $subscriptions->grant($this->team, $this->plans['team'], null, 'Partner'));

        expect($subscription->fresh()->status)->toBe(SubscriptionStatus::Canceled)
            ->and(($this->current)()->plan->key)->toBe('team')
            ->and(($this->current)()->gateway)->toBe('manual');

        // The old period ending charges nothing.
        $before = $this->purchases;
        $this->travelTo($subscription->current_period_end->addMinute());
        ($this->run)();
        expect($this->purchases)->toBe($before);
    });
});

it('records an invoice paid by bank transfer and puts the plan back to active', function () {
    $subscription = ($this->subscribe)();

    ($this->charges)('error');
    $this->travelTo($subscription->current_period_end->addMinute());
    ($this->run)();

    $invoice = Invoice::query()->where('status', InvoiceStatus::Open->value)->firstOrFail();

    $this->actingAs(superadmin());
    app(Subscriptions::class)->asAdmin(fn (Subscriptions $subscriptions) => $subscriptions->markInvoicePaid($invoice, 'Bank transfer, ref 123'));

    expect(($this->current)()->status)->toBe(SubscriptionStatus::Active)
        ->and(($this->current)()->current_period_end->equalTo($subscription->current_period_end->addMonthNoOverflow()))->toBeTrue()
        ->and($invoice->fresh()->status)->toBe(InvoiceStatus::Paid)
        ->and(Payment::query()->where('gateway', 'manual')->value('status'))->toBe(PaymentStatus::Succeeded)
        ->and(auditEntry('billing.invoice.marked_paid')->changes['reason'])->toBe('Bank transfer, ref 123');
});
