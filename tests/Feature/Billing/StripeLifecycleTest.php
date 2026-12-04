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
use App\Models\Coupon;
use App\Models\Invoice;
use App\Models\Payment;
use App\Models\Subscription;
use App\Notifications\Billing\PaymentFailedNotification;
use App\Notifications\Billing\ReceiptNotification;
use App\Notifications\Billing\SubscriptionCancelledNotification;
use Carbon\CarbonImmutable;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Tests\Feature\Billing\BillingWorld;

/*
| Stripe runs the subscription: Zenister sends people to Checkout, then
| follows what Stripe's webhooks say. Every Stripe call here is faked.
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

    // Go to Stripe Checkout for a price and come back with the session completed.
    $this->subscribe = function (string $key = 'pro.USD.month', array $input = []): Subscription {
        BillingWorld::stubStripeCheckout();

        $this->actingAs($this->owner)
            ->post(($this->billing)('subscribe'), ['price_id' => ($this->price)($key)->id, 'gateway' => 'stripe', ...$input], ['X-Inertia' => 'true'])
            ->assertStatus(409)
            ->assertHeader('X-Inertia-Location', 'https://checkout.stripe.com/c/cs_1');

        $checkout = BillingCheckout::query()->where('gateway_reference', 'cs_1')->firstOrFail();

        BillingWorld::stub('GET', '*/v1/subscriptions/sub_1', BillingWorld::stripeSubscription($this->team, ($this->price)($key), [
            'metadata' => ['checkout_id' => $checkout->id],
        ]));

        BillingWorld::stripe('checkout.session.completed', [
            'id' => 'cs_1', 'object' => 'checkout.session', 'mode' => 'subscription', 'status' => 'complete',
            'client_reference_id' => $checkout->id, 'subscription' => 'sub_1', 'customer' => 'cus_1',
        ])->assertOk();

        return ($this->current)();
    };
});

it('runs the whole cycle: sign up, trial, pay, upgrade, failed payment, dunning, cancel', function () {
    // Sign up: a new workspace is on the free plan.
    expect(($this->current)()->plan->key)->toBe('free')
        ->and(($this->channels)())->toBe(3);

    // Trial: no card, no gateway, Pro limits at once.
    $this->actingAs($this->owner)
        ->post(($this->billing)('subscribe'), ['price_id' => ($this->price)('pro.USD.month')->id, 'trial' => true])
        ->assertRedirect();

    $trial = ($this->current)();

    expect($trial->status)->toBe(SubscriptionStatus::Trialing)
        ->and($trial->gateway)->toBe('manual')
        ->and($trial->trial_ends_at->equalTo(now()->addDays(14)))->toBeTrue()
        ->and(($this->channels)())->toBe(10)
        ->and(BillingWorld::sent())->toBe([]);

    // Pay: Stripe Checkout, then its webhooks.
    $this->travel(5)->days();

    $subscription = ($this->subscribe)('pro.USD.month');

    expect($subscription->status)->toBe(SubscriptionStatus::Active)
        ->and($subscription->gateway)->toBe('stripe')
        ->and($subscription->gateway_subscription_id)->toBe('sub_1')
        ->and($subscription->plan->key)->toBe('pro')
        ->and($trial->fresh()->status)->toBe(SubscriptionStatus::Canceled)
        ->and($this->team->subscriptions()->live()->count())->toBe(1)
        ->and(BillingCheckout::query()->value('status'))->toBe(BillingCheckout::COMPLETED);

    $customer = BillingCustomer::for($this->team);

    expect($customer->stripe_id)->toBe('cus_1')
        ->and($customer->paymentMethod())->toMatchArray(['gateway' => 'stripe', 'type' => 'card', 'brand' => 'visa', 'last_four' => '4242', 'expires' => '12/2030']);

    Http::assertSent(fn (Request $request) => str_ends_with($request->url(), '/v1/checkout/sessions')
        && $request['mode'] === 'subscription'
        && $request['customer'] === 'cus_1'
        && $request->hasHeader('Authorization', 'Bearer sk_test_zenister')
        && $request->hasHeader('Stripe-Version', config('billing.stripe.version'))
        && $request['subscription_data']['metadata']['team_id'] === (string) $this->team->id
        && $request['subscription_data']['metadata']['plan_price_id'] === ($this->price)('pro.USD.month')->id);

    BillingWorld::stripe('invoice.paid', BillingWorld::stripeInvoice('in_1', 1200, ['billing_reason' => 'subscription_create']))->assertOk();

    $first = Invoice::query()->where('gateway_invoice_id', 'in_1')->firstOrFail();

    expect($first->number)->toBe('ZN-2026-000001')
        ->and($first->status)->toBe(InvoiceStatus::Paid)
        ->and($first->total_minor)->toBe(1200)
        ->and($first->currency)->toBe('USD')
        ->and($first->subscription_id)->toBe($subscription->id)
        ->and($first->hosted_url)->toBe('https://invoice.stripe.com/i/in_1')
        ->and(Payment::query()->where('gateway_payment_id', 'pi_in_1')->value('status'))->toBe(PaymentStatus::Succeeded);

    Notification::assertSentTo($this->owner, ReceiptNotification::class, fn (ReceiptNotification $receipt) => $receipt->invoice->is($first));

    // Upgrade: Stripe charges the difference and moves the subscription at once.
    $this->travel(10)->days();

    BillingWorld::stub('POST', '*/v1/subscriptions/sub_1', ['id' => 'sub_1', 'status' => 'active']);

    $this->actingAs($this->owner)
        ->post(($this->billing)('subscribe'), ['price_id' => ($this->price)('team.USD.month')->id])
        ->assertRedirect()
        ->assertSessionHasNoErrors();

    expect(($this->current)()->plan->key)->toBe('team')
        ->and(($this->channels)())->toBe(30);

    Http::assertSent(fn (Request $request) => $request->method() === 'POST'
        && str_ends_with($request->url(), '/v1/subscriptions/sub_1')
        && $request['proration_behavior'] === 'always_invoice'
        && $request['payment_behavior'] === 'error_if_incomplete'
        && $request['items'][0]['id'] === 'si_1'
        && (int) $request['proration_date'] === now()->getTimestamp());

    BillingWorld::stripe('invoice.paid', BillingWorld::stripeInvoice('in_2', 800, ['billing_reason' => 'subscription_update']))->assertOk();

    expect(Invoice::query()->where('gateway_invoice_id', 'in_2')->value('kind'))->toBe(Invoice::KIND_PRORATION)
        ->and(Invoice::query()->where('gateway_invoice_id', 'in_2')->value('number'))->toBe('ZN-2026-000002');

    // The renewal fails: past due, the plan stays, the owner is told.
    $this->travelTo($subscription->current_period_end->addHour());

    BillingWorld::stripe('invoice.payment_failed', BillingWorld::stripeInvoice('in_3', 2400, ['status' => 'open', 'amount_paid' => 0]))->assertOk();

    $pastDue = ($this->current)();

    expect($pastDue->status)->toBe(SubscriptionStatus::PastDue)
        ->and($pastDue->grace_ends_at->equalTo(now()->addDays(7)))->toBeTrue()
        ->and($pastDue->next_dunning_at->equalTo(now()->addDay()))->toBeTrue()
        ->and(($this->channels)())->toBe(30)
        ->and(Invoice::query()->where('gateway_invoice_id', 'in_3')->value('status'))->toBe(InvoiceStatus::Open)
        ->and(Payment::query()->where('gateway_payment_id', 'pi_in_3')->value('status'))->toBe(PaymentStatus::Failed);

    Notification::assertSentToTimes($this->owner, PaymentFailedNotification::class, 1);

    // Dunning, day 1: the card is tried again and declined again.
    $this->travel(1)->days();

    BillingWorld::stub('POST', '*/v1/invoices/in_3/pay', Http::response([
        'error' => ['type' => 'card_error', 'code' => 'card_declined', 'decline_code' => 'insufficient_funds', 'message' => 'Your card has insufficient funds.'],
    ], 402));

    $this->artisan('billing:run')->assertSuccessful();

    $retried = ($this->current)();

    expect($retried->status)->toBe(SubscriptionStatus::PastDue)
        ->and($retried->dunning_step)->toBe(1)
        ->and($retried->next_dunning_at->equalTo($retried->past_due_since->addDays(3)))->toBeTrue();

    Notification::assertSentToTimes($this->owner, PaymentFailedNotification::class, 2);

    // Dunning, day 3: this time the charge goes through.
    $this->travel(2)->days();

    BillingWorld::stub('POST', '*/v1/invoices/in_3/pay', BillingWorld::stripeInvoice('in_3', 2400));

    $this->artisan('billing:run')->assertSuccessful();

    $recovered = ($this->current)();

    expect($recovered->status)->toBe(SubscriptionStatus::Active)
        ->and($recovered->grace_ends_at)->toBeNull()
        ->and($recovered->next_dunning_at)->toBeNull()
        ->and(Invoice::query()->where('gateway_invoice_id', 'in_3')->value('status'))->toBe(InvoiceStatus::Paid)
        ->and(Payment::query()->where('gateway_payment_id', 'pi_in_3')->value('status'))->toBe(PaymentStatus::Succeeded);

    Notification::assertSentToTimes($this->owner, PaymentFailedNotification::class, 2);
    Notification::assertSentToTimes($this->owner, ReceiptNotification::class, 3);

    // Stripe's own webhook about the same payment changes nothing more.
    BillingWorld::stripe('invoice.paid', BillingWorld::stripeInvoice('in_3', 2400))->assertOk();

    expect(Invoice::query()->count())->toBe(3)
        ->and(Payment::query()->count())->toBe(3);
    Notification::assertSentToTimes($this->owner, ReceiptNotification::class, 3);

    // Cancel: the plan runs out with the paid period.
    $this->actingAs($this->owner)
        ->post(($this->billing)('cancel'), ['reason' => 'Too many features'])
        ->assertRedirect()
        ->assertSessionHasNoErrors();

    $cancelling = ($this->current)();

    expect($cancelling->cancel_at_period_end)->toBeTrue()
        ->and($cancelling->cancel_reason)->toBe('Too many features')
        ->and($cancelling->status)->toBe(SubscriptionStatus::Active)
        ->and(($this->channels)())->toBe(30);

    Http::assertSent(fn (Request $request) => $request->method() === 'POST'
        && str_ends_with($request->url(), '/v1/subscriptions/sub_1')
        && $request['cancel_at_period_end'] === 'true');

    Notification::assertSentTo($this->owner, SubscriptionCancelledNotification::class, fn ($notification) => $notification->reason === SubscriptionCancelledNotification::SCHEDULED);

    // The period ends: Stripe deletes the subscription, the workspace is free again.
    $this->travel(40)->days();

    BillingWorld::stripe('customer.subscription.deleted', BillingWorld::stripeSubscription($this->team, ($this->price)('team.USD.month'), ['status' => 'canceled']))->assertOk();

    expect($cancelling->fresh()->status)->toBe(SubscriptionStatus::Canceled)
        ->and(($this->current)()->plan->key)->toBe('free')
        ->and(($this->current)()->gateway)->toBe('manual')
        ->and(($this->channels)())->toBe(3)
        ->and($this->team->subscriptions()->live()->count())->toBe(1);

    Notification::assertSentTo($this->owner, SubscriptionCancelledNotification::class, fn ($notification) => $notification->reason === SubscriptionCancelledNotification::ENDED);
});

it('ends the plan when the grace period runs out', function () {
    $subscription = ($this->subscribe)();

    $this->travelTo($subscription->current_period_end->addHour());

    BillingWorld::stripe('invoice.payment_failed', BillingWorld::stripeInvoice('in_9', 1200, ['status' => 'open', 'amount_paid' => 0]))->assertOk();

    BillingWorld::stub('POST', '*/v1/invoices/in_9/pay', Http::response(['error' => ['code' => 'card_declined', 'decline_code' => 'generic_decline', 'message' => 'Declined.']], 402));
    BillingWorld::stub('DELETE', '*/v1/subscriptions/sub_1', ['id' => 'sub_1', 'status' => 'canceled']);

    // Retries on day 1, 3 and 5; on day 7 the grace period is over.
    foreach ([1, 3, 5] as $step => $day) {
        $this->travelTo($subscription->current_period_end->addHour()->addDays($day)->addMinute());
        $this->artisan('billing:run')->assertSuccessful();

        expect(($this->current)()->dunning_step)->toBe($step + 1)
            ->and(($this->current)()->status)->toBe(SubscriptionStatus::PastDue);
    }

    expect(($this->current)()->next_dunning_at)->toBeNull();
    Notification::assertSentToTimes($this->owner, PaymentFailedNotification::class, 4);

    $this->travelTo($subscription->current_period_end->addHour()->addDays(7)->addMinute());
    $this->artisan('billing:run')->assertSuccessful();

    expect($subscription->fresh()->status)->toBe(SubscriptionStatus::Expired)
        ->and(($this->current)()->plan->key)->toBe('free')
        ->and(($this->channels)())->toBe(3)
        ->and(Invoice::query()->where('gateway_invoice_id', 'in_9')->value('status'))->toBe(InvoiceStatus::Uncollectible);

    Http::assertSent(fn (Request $request) => $request->method() === 'DELETE' && str_ends_with($request->url(), '/v1/subscriptions/sub_1'));
    Notification::assertSentTo($this->owner, SubscriptionCancelledNotification::class, fn ($notification) => $notification->reason === SubscriptionCancelledNotification::UNPAID);
});

describe('replayed and out-of-order events', function () {
    it('applies a replayed event once', function () {
        ($this->subscribe)();

        $invoice = BillingWorld::stripeInvoice('in_1', 1200, ['billing_reason' => 'subscription_create']);

        BillingWorld::stripe('invoice.paid', $invoice, 'evt_same')->assertOk();
        BillingWorld::stripe('invoice.paid', $invoice, 'evt_same')->assertOk();
        // The same news again under another event id (Stripe also sends invoice.payment_succeeded).
        BillingWorld::stripe('invoice.paid', $invoice, 'evt_other')->assertOk();

        $stored = BillingEvent::query()->where('event_id', 'evt_same')->get();

        expect($stored)->toHaveCount(1)
            ->and($stored[0]->status)->toBe(BillingEvent::PROCESSED)
            ->and($stored[0]->attempts)->toBe(1)
            ->and(BillingEvent::query()->where('event_id', 'evt_other')->value('status'))->toBe(BillingEvent::IGNORED)
            ->and(Invoice::query()->count())->toBe(1)
            ->and(Payment::query()->count())->toBe(1);

        Notification::assertSentToTimes($this->owner, ReceiptNotification::class, 1);
    });

    it('takes the invoice before the checkout', function () {
        BillingWorld::stubStripeCheckout();

        $this->actingAs($this->owner)->post(($this->billing)('subscribe'), ['price_id' => ($this->price)('pro.USD.month')->id, 'gateway' => 'stripe'], ['X-Inertia' => 'true'])->assertStatus(409);

        $checkout = BillingCheckout::query()->firstOrFail();

        BillingWorld::stub('GET', '*/v1/subscriptions/sub_1', BillingWorld::stripeSubscription($this->team, ($this->price)('pro.USD.month'), ['metadata' => ['checkout_id' => $checkout->id]]));

        // invoice.paid arrives first: the subscription is fetched and brought in.
        BillingWorld::stripe('invoice.paid', BillingWorld::stripeInvoice('in_1', 1200, ['billing_reason' => 'subscription_create']))->assertOk();

        $subscription = ($this->current)();

        expect($subscription->gateway_subscription_id)->toBe('sub_1')
            ->and($subscription->status)->toBe(SubscriptionStatus::Active)
            ->and(Invoice::query()->value('subscription_id'))->toBe($subscription->id)
            ->and($checkout->fresh()->status)->toBe(BillingCheckout::COMPLETED);

        // Then the events that "should" have come first.
        BillingWorld::stripe('customer.subscription.created', BillingWorld::stripeSubscription($this->team, ($this->price)('pro.USD.month'), ['status' => 'incomplete']), created: now()->subMinute()->getTimestamp())->assertOk();
        BillingWorld::stripe('checkout.session.completed', ['id' => 'cs_1', 'client_reference_id' => $checkout->id, 'subscription' => 'sub_1', 'customer' => 'cus_1'])->assertOk();

        expect(Subscription::query()->where('gateway', 'stripe')->count())->toBe(1)
            ->and(($this->current)()->status)->toBe(SubscriptionStatus::Active)
            ->and(Invoice::query()->count())->toBe(1);
    });

    it('ignores subscription news older than what it knows', function () {
        ($this->subscribe)();

        $newer = now()->addMinutes(2)->getTimestamp();
        $older = now()->addMinute()->getTimestamp();

        BillingWorld::stripe('customer.subscription.updated', BillingWorld::stripeSubscription($this->team, ($this->price)('pro.USD.month'), ['cancel_at_period_end' => true]), created: $newer)->assertOk();
        BillingWorld::stripe('customer.subscription.updated', BillingWorld::stripeSubscription($this->team, ($this->price)('pro.USD.month'), ['cancel_at_period_end' => false]), 'evt_stale', $older)->assertOk();

        expect(($this->current)()->cancel_at_period_end)->toBeTrue()
            ->and(BillingEvent::query()->where('event_id', 'evt_stale')->value('status'))->toBe(BillingEvent::IGNORED);
    });

    it('ignores a failure that arrives after the payment went through', function () {
        $subscription = ($this->subscribe)();

        $this->travelTo($subscription->current_period_end->addHour());

        BillingWorld::stripe('invoice.paid', BillingWorld::stripeInvoice('in_2', 1200))->assertOk();
        BillingWorld::stripe('invoice.payment_failed', BillingWorld::stripeInvoice('in_2', 1200, ['status' => 'open', 'amount_paid' => 0]), created: now()->subMinutes(5)->getTimestamp())->assertOk();

        expect(($this->current)()->status)->toBe(SubscriptionStatus::Active)
            ->and(Invoice::query()->where('gateway_invoice_id', 'in_2')->value('status'))->toBe(InvoiceStatus::Paid)
            ->and(Payment::query()->where('gateway_payment_id', 'pi_in_2')->value('status'))->toBe(PaymentStatus::Succeeded);

        Notification::assertNotSentTo($this->owner, PaymentFailedNotification::class);
    });

    it('moves the period forward from the invoice when the subscription event is lost', function () {
        $subscription = ($this->subscribe)();
        $next = $subscription->current_period_end;

        $this->travelTo($next->addHour());

        BillingWorld::stripe('invoice.paid', BillingWorld::stripeInvoice('in_2', 1200, [
            'lines' => ['data' => [['period' => ['start' => $next->getTimestamp(), 'end' => $next->addMonthNoOverflow()->getTimestamp()]]]],
        ]))->assertOk();

        expect(($this->current)()->current_period_end->equalTo($next->addMonthNoOverflow()))->toBeTrue();
    });

    it('never revives a subscription that ended', function () {
        $subscription = ($this->subscribe)();

        BillingWorld::stripe('customer.subscription.deleted', BillingWorld::stripeSubscription($this->team, ($this->price)('pro.USD.month'), ['status' => 'canceled']))->assertOk();
        BillingWorld::stripe('customer.subscription.updated', BillingWorld::stripeSubscription($this->team, ($this->price)('pro.USD.month')), created: now()->addMinute()->getTimestamp())->assertOk();
        BillingWorld::stripe('customer.subscription.deleted', BillingWorld::stripeSubscription($this->team, ($this->price)('pro.USD.month'), ['status' => 'canceled']))->assertOk();

        expect($subscription->fresh()->status)->toBe(SubscriptionStatus::Canceled)
            ->and(($this->current)()->plan->key)->toBe('free')
            ->and($this->team->subscriptions()->count())->toBe(3);

        Notification::assertSentToTimes($this->owner, SubscriptionCancelledNotification::class, 1);
    });

    it('acknowledges events about customers it does not know', function () {
        BillingWorld::stripe('invoice.paid', BillingWorld::stripeInvoice('in_x', 5000, ['customer' => 'cus_someone_else', 'subscription' => null]), 'evt_foreign')->assertOk();
        BillingWorld::stripe('customer.subscription.updated', ['id' => 'sub_other', 'customer' => 'cus_someone_else', 'status' => 'active', 'metadata' => []], 'evt_foreign_2')->assertOk();

        expect(BillingEvent::query()->whereIn('event_id', ['evt_foreign', 'evt_foreign_2'])->pluck('status')->unique()->all())->toBe([BillingEvent::IGNORED])
            ->and(Invoice::query()->count())->toBe(0);
    });

    it('answers 500 and keeps the event when Stripe cannot be asked, then applies it on the next delivery', function () {
        BillingWorld::stubStripeCheckout();

        $this->actingAs($this->owner)->post(($this->billing)('subscribe'), ['price_id' => ($this->price)('pro.USD.month')->id, 'gateway' => 'stripe'], ['X-Inertia' => 'true'])->assertStatus(409);

        $checkout = BillingCheckout::query()->firstOrFail();
        $session = ['id' => 'cs_1', 'client_reference_id' => $checkout->id, 'subscription' => 'sub_1', 'customer' => 'cus_1'];

        BillingWorld::stub('GET', '*/v1/subscriptions/sub_1', Http::response(['error' => ['message' => 'Stripe is down']], 503));

        BillingWorld::stripe('checkout.session.completed', $session, 'evt_retry')->assertStatus(500);

        expect(BillingEvent::query()->where('event_id', 'evt_retry')->value('status'))->toBe(BillingEvent::FAILED)
            ->and(($this->current)()->plan->key)->toBe('free');

        BillingWorld::stub('GET', '*/v1/subscriptions/sub_1', BillingWorld::stripeSubscription($this->team, ($this->price)('pro.USD.month')));

        BillingWorld::stripe('checkout.session.completed', $session, 'evt_retry')->assertOk();

        expect(BillingEvent::query()->where('event_id', 'evt_retry')->value('status'))->toBe(BillingEvent::PROCESSED)
            ->and(($this->current)()->plan->key)->toBe('pro');
    });
});

it('confirms a checkout on the way back, before the webhook', function () {
    BillingWorld::stubStripeCheckout();

    $this->actingAs($this->owner)->post(($this->billing)('subscribe'), ['price_id' => ($this->price)('pro.USD.month')->id, 'gateway' => 'stripe'], ['X-Inertia' => 'true'])->assertStatus(409);

    $checkout = BillingCheckout::query()->firstOrFail();

    BillingWorld::stub('GET', '*/v1/checkout/sessions/cs_1', ['id' => 'cs_1', 'status' => 'complete', 'client_reference_id' => $checkout->id, 'subscription' => 'sub_1', 'customer' => 'cus_1']);
    BillingWorld::stub('GET', '*/v1/subscriptions/sub_1', BillingWorld::stripeSubscription($this->team, ($this->price)('pro.USD.month')));

    $this->actingAs($this->owner)
        ->get(($this->billing)("back/{$checkout->id}?state=success"))
        ->assertRedirect(route('billing.show', ['team' => $this->team->slug]));

    expect(($this->current)()->plan->key)->toBe('pro')
        ->and($checkout->fresh()->status)->toBe(BillingCheckout::COMPLETED);
});

it('leaves everything as it was when checkout is cancelled', function () {
    BillingWorld::stubStripeCheckout();

    $this->actingAs($this->owner)->post(($this->billing)('subscribe'), ['price_id' => ($this->price)('pro.USD.month')->id, 'gateway' => 'stripe'], ['X-Inertia' => 'true'])->assertStatus(409);

    $checkout = BillingCheckout::query()->firstOrFail();

    BillingWorld::stub('GET', '*/v1/checkout/sessions/cs_1', ['id' => 'cs_1', 'status' => 'open']);

    $this->actingAs($this->owner)->get(($this->billing)("back/{$checkout->id}?state=cancelled"))->assertRedirect();

    expect($checkout->fresh()->status)->toBe(BillingCheckout::CANCELED)
        ->and(($this->current)()->plan->key)->toBe('free');
});

it('schedules a downgrade at Stripe and follows it when it happens', function () {
    $subscription = ($this->subscribe)('team.USD.month');

    BillingWorld::stub('POST', '*/v1/subscription_schedules', [
        'id' => 'sub_sched_1',
        'phases' => [['start_date' => $subscription->current_period_start->getTimestamp(), 'end_date' => $subscription->current_period_end->getTimestamp(), 'items' => [['price' => 'price_team_month', 'quantity' => 1]]]],
    ]);
    BillingWorld::stub('POST', '*/v1/subscription_schedules/sub_sched_1', ['id' => 'sub_sched_1']);

    $this->actingAs($this->owner)->post(($this->billing)('subscribe'), ['price_id' => ($this->price)('pro.USD.month')->id])->assertSessionHasNoErrors();

    $pending = ($this->current)();

    // Still Team until the period ends.
    expect($pending->plan->key)->toBe('team')
        ->and($pending->pending_plan_price_id)->toBe(($this->price)('pro.USD.month')->id)
        ->and($pending->meta['schedule_ref'])->toBe('sub_sched_1')
        ->and(($this->channels)())->toBe(30);

    Http::assertSent(fn (Request $request) => str_ends_with($request->url(), '/v1/subscription_schedules/sub_sched_1')
        && $request['end_behavior'] === 'release'
        && $request['phases'][0]['items'][0]['price'] === 'price_team_month'
        && (int) $request['phases'][0]['end_date'] === $subscription->current_period_end->getTimestamp()
        && (int) $request['phases'][1]['iterations'] === 1);

    // The period ends: Stripe moves the subscription to the Pro price.
    $this->travelTo($subscription->current_period_end->addMinute());

    $proPrice = DB::table('billing_gateway_refs')->where(['kind' => 'price', 'local_key' => ($this->price)('pro.USD.month')->id])->value('remote_id');

    BillingWorld::stripe('customer.subscription.updated', BillingWorld::stripeSubscription($this->team, ($this->price)('team.USD.month'), [
        'items' => ['data' => [['id' => 'si_1', 'price' => ['id' => $proPrice]]]],
        'current_period_start' => now()->getTimestamp(),
        'current_period_end' => now()->addMonthNoOverflow()->getTimestamp(),
    ]))->assertOk();

    $moved = ($this->current)();

    expect($moved->plan->key)->toBe('pro')
        ->and($moved->pending_plan_price_id)->toBeNull()
        ->and(($this->channels)())->toBe(10);
});

it('calls a scheduled downgrade off', function () {
    $subscription = ($this->subscribe)('team.USD.month');

    $subscription->forceFill(['pending_plan_price_id' => ($this->price)('pro.USD.month')->id, 'meta' => ['schedule_ref' => 'sub_sched_1']])->save();

    BillingWorld::stub('GET', '*/v1/subscriptions/sub_1', BillingWorld::stripeSubscription($this->team, ($this->price)('team.USD.month'), ['schedule' => 'sub_sched_1']));
    BillingWorld::stub('POST', '*/v1/subscription_schedules/sub_sched_1/release', ['id' => 'sub_sched_1', 'status' => 'released']);

    $this->actingAs($this->owner)->delete(($this->billing)('change'))->assertSessionHasNoErrors();

    expect(($this->current)()->pending_plan_price_id)->toBeNull()
        ->and(($this->current)()->meta['schedule_ref'])->toBeNull()
        ->and(BillingWorld::sent())->toContain('POST /v1/subscription_schedules/sub_sched_1/release');
});

it('does not change the plan when the card is declined on upgrade', function () {
    ($this->subscribe)('pro.USD.month');

    BillingWorld::stub('POST', '*/v1/subscriptions/sub_1', Http::response(['error' => ['type' => 'card_error', 'code' => 'card_declined', 'decline_code' => 'generic_decline', 'message' => 'Your card was declined.']], 402));

    $this->actingAs($this->owner)
        ->post(($this->billing)('subscribe'), ['price_id' => ($this->price)('team.USD.month')->id])
        ->assertSessionHasErrors('billing');

    expect(($this->current)()->plan->key)->toBe('pro');
});

it('gives Stripe the coupon and the tax rate at checkout', function () {
    config(['billing.tax.rate' => '8']);

    Coupon::query()->create(['code' => 'LAUNCH20', 'name' => 'Launch', 'percent_off' => '20.00', 'duration' => 'repeating', 'duration_months' => 3]);

    BillingWorld::stub('POST', '*/v1/coupons', ['id' => 'coupon_1']);
    BillingWorld::stub('POST', '*/v1/tax_rates', ['id' => 'txr_1']);

    // Billed in MYR through Stripe: SST applies.
    $subscription = ($this->subscribe)('pro.MYR.month', ['coupon' => 'launch20']);

    Http::assertSent(fn (Request $request) => str_ends_with($request->url(), '/v1/coupons')
        && $request['percent_off'] === '20' && $request['duration'] === 'repeating' && (int) $request['duration_in_months'] === 3);
    Http::assertSent(fn (Request $request) => str_ends_with($request->url(), '/v1/tax_rates')
        && $request['percentage'] === '8' && $request['inclusive'] === 'false');
    Http::assertSent(fn (Request $request) => str_ends_with($request->url(), '/v1/checkout/sessions')
        && $request['discounts'][0]['coupon'] === 'coupon_1'
        && $request['subscription_data']['default_tax_rates'][0] === 'txr_1');

    $coupon = Coupon::query()->firstOrFail();

    expect($subscription->coupon_id)->toBe($coupon->id)
        ->and($subscription->coupon_ends_at->equalTo(now()->addMonthsNoOverflow(3)))->toBeTrue()
        ->and($coupon->times_redeemed)->toBe(1);

});

it('refunds through Stripe and follows the refund webhook', function () {
    ($this->subscribe)();

    BillingWorld::stripe('invoice.paid', BillingWorld::stripeInvoice('in_1', 1200, ['billing_reason' => 'subscription_create']))->assertOk();

    $payment = Payment::query()->firstOrFail();

    BillingWorld::stub('POST', '*/v1/refunds', ['id' => 're_1', 'amount' => 500, 'status' => 'succeeded']);

    $this->actingAs(superadmin());

    app(Subscriptions::class)->asAdmin(fn (Subscriptions $subscriptions) => $subscriptions->refund($payment, 500, 'Goodwill'));

    Http::assertSent(fn (Request $request) => str_ends_with($request->url(), '/v1/refunds') && $request['payment_intent'] === 'pi_in_1' && (int) $request['amount'] === 500);

    expect($payment->fresh()->status)->toBe(PaymentStatus::PartiallyRefunded)
        ->and($payment->fresh()->refunded_minor)->toBe(500)
        ->and(auditEntry('billing.payment.refunded')->actor_type->value)->toBe('admin');

    // Stripe reports the rest refunded from its dashboard.
    BillingWorld::stripe('charge.refunded', ['id' => 'ch_in_1', 'object' => 'charge', 'payment_intent' => 'pi_in_1', 'amount_refunded' => 1200])->assertOk();

    expect($payment->fresh()->status)->toBe(PaymentStatus::Refunded)
        ->and($payment->fresh()->refunded_minor)->toBe(1200)
        ->and(Invoice::query()->value('status'))->toBe(InvoiceStatus::Refunded);
});

it('opens the Stripe customer portal for the owner', function () {
    ($this->subscribe)();

    BillingWorld::stub('POST', '*/v1/billing_portal/sessions', ['id' => 'bps_1', 'url' => 'https://billing.stripe.com/p/session/bps_1']);

    $this->actingAs($this->owner)
        ->post(($this->billing)('portal'), [], ['X-Inertia' => 'true'])
        ->assertStatus(409)
        ->assertHeader('X-Inertia-Location', 'https://billing.stripe.com/p/session/bps_1');

    Http::assertSent(fn (Request $request) => str_ends_with($request->url(), '/v1/billing_portal/sessions') && $request['customer'] === 'cus_1');
});
