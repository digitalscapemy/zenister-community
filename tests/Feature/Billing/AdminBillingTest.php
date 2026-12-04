<?php

use App\Billing\Subscriptions;
use App\Enums\InvoiceStatus;
use App\Enums\PaymentStatus;
use App\Enums\SubscriptionStatus;
use App\Filament\Resources\Coupons\CouponResource;
use App\Filament\Resources\Coupons\Pages\ManageCoupons;
use App\Filament\Resources\Invoices\Pages\ListInvoices;
use App\Filament\Resources\Payments\Pages\ListPayments;
use App\Filament\Resources\Payments\PaymentResource;
use App\Filament\Resources\Plans\Pages\EditPlan;
use App\Filament\Resources\Subscriptions\Pages\ListSubscriptions;
use App\Filament\Resources\Teams\Pages\ListTeams;
use App\Filament\Resources\Teams\Pages\ViewTeam;
use App\Models\Coupon;
use App\Models\Invoice;
use App\Models\Payment;
use App\Models\Subscription;
use App\Notifications\Billing\SubscriptionCancelledNotification;
use Carbon\CarbonImmutable;
use Filament\Actions\Testing\TestAction;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Livewire\Livewire;
use Tests\Feature\Billing\BillingWorld;

/*
| /admin, Billing: coupons, subscriptions, invoices, payments, and giving a
| workspace a plan. Every change is the admin's in the audit log.
*/

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2026-06-01 09:00:00'));

    BillingWorld::boot();
    Notification::fake();

    $this->plans = BillingWorld::plans();
    [$this->owner, $this->team] = BillingWorld::owner();
    $this->admin = superadmin();

    $this->price = fn (string $key) => $this->plans['prices'][$key];
    $this->current = fn (): ?Subscription => app(Subscriptions::class)->current($this->team);

    // A workspace paying for a plan at a gateway, with one paid invoice.
    $this->paying = function (string $gateway, string $key = 'pro.MYR.month'): Subscription {
        $subscription = tap($this->team->subscriptions()->live()->first())->update([
            'plan_id' => ($this->price)($key)->plan_id,
            'plan_price_id' => ($this->price)($key)->id,
            'gateway' => $gateway,
            'gateway_subscription_id' => $gateway === 'stripe' ? 'sub_1' : null,
            'status' => SubscriptionStatus::Active,
            'current_period_start' => now(),
            'current_period_end' => now()->addMonthNoOverflow(),
        ]);

        $invoice = Invoice::query()->create([
            'team_id' => $this->team->id, 'subscription_id' => $subscription->id, 'number' => 'ZN-2026-000001', 'kind' => Invoice::KIND_SUBSCRIPTION,
            'status' => InvoiceStatus::Paid, 'currency' => 'MYR', 'subtotal_minor' => 4900, 'total_minor' => 4900,
            'lines' => [['description' => 'Pro plan, monthly', 'amount_minor' => 4900]], 'gateway' => $gateway, 'issued_at' => now(), 'paid_at' => now(),
        ]);

        Payment::query()->create([
            'team_id' => $this->team->id, 'invoice_id' => $invoice->id, 'gateway' => $gateway,
            'gateway_payment_id' => $gateway === 'stripe' ? 'pi_1' : 'pur_1', 'method' => 'card', 'status' => PaymentStatus::Succeeded,
            'amount_minor' => 4900, 'currency' => 'MYR', 'paid_at' => now(),
        ]);

        return $subscription;
    };
});

it('keeps the billing pages for superadmins', function (string $path) {
    $this->actingAs($this->owner)->get($path)->assertForbidden();
    $this->actingAs($this->admin)->get($path)->assertOk();
})->with(['/admin/coupons', '/admin/subscriptions', '/admin/invoices', '/admin/payments']);

describe('coupons', function () {
    it('creates a percentage coupon', function () {
        $this->actingAs($this->admin);

        Livewire::test(ManageCoupons::class)
            ->callAction('create', data: [
                'code' => 'launch-20', 'name' => 'Launch', 'kind' => 'percent', 'percent_off' => 20,
                'duration' => Coupon::REPEATING, 'duration_months' => 3, 'max_redemptions' => 100,
                'plan_ids' => [$this->plans['pro']->id], 'status' => 'active',
            ])
            ->assertHasNoFormErrors();

        $coupon = Coupon::query()->firstOrFail();

        expect($coupon->code)->toBe('LAUNCH-20')
            ->and($coupon->percentBasisPoints())->toBe(2000)
            ->and($coupon->amount_off_minor)->toBeNull()
            ->and($coupon->duration_months)->toBe(3)
            ->and($coupon->max_redemptions)->toBe(100)
            ->and($coupon->plan_ids)->toBe([$this->plans['pro']->id])
            ->and(auditEntry('admin.coupon.created')->actor_id)->toBe($this->admin->id);
    });

    it('creates a fixed-amount coupon in one currency, for every plan', function () {
        $this->actingAs($this->admin);

        Livewire::test(ManageCoupons::class)
            ->callAction('create', data: [
                'code' => 'TENOFF', 'name' => 'Ten off', 'kind' => 'amount', 'amount_off_minor' => 1000, 'currency' => 'MYR',
                'duration' => Coupon::ONCE, 'status' => 'active',
            ])
            ->assertHasNoFormErrors();

        $coupon = Coupon::query()->firstOrFail();

        expect($coupon->isPercent())->toBeFalse()
            ->and($coupon->amount_off_minor)->toBe(1000)
            ->and($coupon->currency)->toBe('MYR')
            ->and($coupon->duration_months)->toBeNull()
            ->and($coupon->plan_ids)->toBeNull();
    });

    it('needs what its kind and duration need, and a code nobody has', function () {
        $this->actingAs($this->admin);

        Coupon::query()->create(['code' => 'TAKEN', 'name' => 'Taken', 'percent_off' => '10.00', 'duration' => Coupon::ONCE]);

        Livewire::test(ManageCoupons::class)
            ->callAction('create', data: ['code' => 'taken', 'name' => 'Again', 'kind' => 'amount', 'duration' => Coupon::REPEATING, 'status' => 'active'])
            ->assertHasFormErrors(['code', 'amount_off_minor', 'currency', 'duration_months']);

        expect(Coupon::query()->count())->toBe(1);
    });

    it('archives a coupon, and only deletes one nobody used', function () {
        $this->actingAs($this->admin);

        $used = Coupon::query()->create(['code' => 'USED', 'name' => 'Used', 'percent_off' => '10.00', 'duration' => Coupon::ONCE, 'times_redeemed' => 3]);
        $fresh = Coupon::query()->create(['code' => 'FRESH', 'name' => 'Fresh', 'percent_off' => '10.00', 'duration' => Coupon::ONCE]);

        Livewire::test(ManageCoupons::class)
            ->callAction(TestAction::make('edit')->table($used), data: ['name' => 'Used up', 'status' => 'archived'])
            ->assertHasNoFormErrors();

        // What it gives stays as it was: people already have it.
        expect($used->fresh()->status)->toBe('archived')
            ->and($used->fresh()->name)->toBe('Used up')
            ->and($used->fresh()->percentBasisPoints())->toBe(1000)
            ->and(auditEntry('admin.coupon.updated')->changes['fields_changed'])->toBe(['name', 'status'])
            ->and(CouponResource::canDelete($used))->toBeFalse()
            ->and(CouponResource::canDelete($fresh))->toBeTrue();

        Livewire::test(ManageCoupons::class)->callAction(TestAction::make('delete')->table($fresh));

        expect(Coupon::query()->pluck('code')->all())->toBe(['USED'])
            ->and(auditEntry('admin.coupon.deleted'))->not->toBeNull();
    });
});

describe('subscriptions', function () {
    it('lists live subscriptions, paid and not', function () {
        $paying = ($this->paying)('chip');
        [, $other] = BillingWorld::owner();

        $ended = Subscription::factory()->canceled()->create(['team_id' => $other->id, 'plan_id' => $this->plans['pro']->id]);

        $this->actingAs($this->admin);

        Livewire::test(ListSubscriptions::class)
            ->assertCanSeeTableRecords([$paying, $other->subscriptions()->live()->first()])
            ->assertCanNotSeeTableRecords([$ended])
            ->filterTable('paid')
            ->assertCanSeeTableRecords([$paying])
            ->assertCanNotSeeTableRecords([$other->subscriptions()->live()->first()])
            ->removeTableFilter('paid')
            ->removeTableFilter('live')
            ->assertCanSeeTableRecords([$ended]);
    });

    it('cancels at Stripe at the end of the period', function () {
        $subscription = ($this->paying)('stripe');

        BillingWorld::stub('POST', '*/v1/subscriptions/sub_1', ['id' => 'sub_1', 'cancel_at_period_end' => true]);

        $this->actingAs($this->admin);

        Livewire::test(ListSubscriptions::class)
            ->callAction(TestAction::make('cancel')->table($subscription), data: ['when' => 'period_end', 'reason' => 'Asked by email'])
            ->assertHasNoFormErrors();

        Http::assertSent(fn (Request $request) => str_ends_with($request->url(), '/v1/subscriptions/sub_1') && $request['cancel_at_period_end'] === 'true');

        $entry = auditEntry('billing.subscription.canceled');

        expect($subscription->fresh()->cancel_at_period_end)->toBeTrue()
            ->and($subscription->fresh()->cancel_reason)->toBe('Admin: Asked by email')
            ->and($entry->actor_type->value)->toBe('admin')
            ->and($entry->actor_id)->toBe($this->admin->id)
            ->and($entry->team_id)->toBe($this->team->id);

        // And undoes it.
        BillingWorld::stub('POST', '*/v1/subscriptions/sub_1', ['id' => 'sub_1', 'cancel_at_period_end' => false]);

        Livewire::test(ListSubscriptions::class)->callAction(TestAction::make('resume')->table($subscription));

        expect($subscription->fresh()->cancel_at_period_end)->toBeFalse();
    });

    it('cancels right now and puts the workspace back on the default plan', function () {
        $subscription = ($this->paying)('stripe');

        BillingWorld::stub('DELETE', '*/v1/subscriptions/sub_1', ['id' => 'sub_1', 'status' => 'canceled']);

        $this->actingAs($this->admin);

        Livewire::test(ListSubscriptions::class)->callAction(TestAction::make('cancel')->table($subscription), data: ['when' => 'now']);

        expect($subscription->fresh()->status)->toBe(SubscriptionStatus::Canceled)
            ->and(($this->current)()->plan->key)->toBe('free')
            ->and(BillingWorld::sent())->toBe(['DELETE /v1/subscriptions/sub_1']);

        Notification::assertSentTo($this->owner, SubscriptionCancelledNotification::class);
    });

    it('changes nothing when the gateway refuses, and says why', function () {
        $subscription = ($this->paying)('stripe');

        BillingWorld::stub('DELETE', '*/v1/subscriptions/sub_1', Http::response(['error' => ['message' => 'Rate limited']], 429));

        $this->actingAs($this->admin);

        Livewire::test(ListSubscriptions::class)
            ->callAction(TestAction::make('cancel')->table($subscription), data: ['when' => 'now'])
            ->assertNotified('Not done');

        expect($subscription->fresh()->status)->toBe(SubscriptionStatus::Active);
    });
});

describe('giving a plan', function () {
    it('gives a workspace a plan until a date, at no charge', function () {
        $this->actingAs($this->admin);

        Livewire::test(ListTeams::class)
            ->callAction(TestAction::make('grantPlan')->table($this->team), data: [
                'plan_id' => $this->plans['team']->id, 'until' => '2026-09-01 00:00:00', 'note' => 'Launch partner',
            ])
            ->assertHasNoFormErrors();

        $granted = ($this->current)();
        $entry = auditEntry('billing.subscription.granted');

        expect($granted->plan->key)->toBe('team')
            ->and($granted->gateway)->toBe('manual')
            ->and($granted->plan_price_id)->toBeNull()
            ->and($granted->current_period_end->toDateString())->toBe('2026-09-01')
            ->and($granted->meta)->toMatchArray(['comped' => true, 'note' => 'Launch partner'])
            ->and($entry->actor_id)->toBe($this->admin->id)
            ->and($entry->changes)->toMatchArray(['from' => 'free', 'to' => 'team', 'note' => 'Launch partner'])
            ->and(Invoice::query()->count())->toBe(0)
            ->and(BillingWorld::sent())->toBe([]);
    });

    it('stops the charges of a paying workspace first', function () {
        $paying = ($this->paying)('stripe');

        BillingWorld::stub('DELETE', '*/v1/subscriptions/sub_1', ['id' => 'sub_1', 'status' => 'canceled']);

        $this->actingAs($this->admin);

        Livewire::test(ViewTeam::class, ['record' => $this->team->getRouteKey()])
            ->callAction('grantPlan', data: ['plan_id' => $this->plans['team']->id, 'note' => 'Moved to an agreement']);

        expect($paying->fresh()->status)->toBe(SubscriptionStatus::Canceled)
            ->and(($this->current)()->plan->key)->toBe('team')
            ->and(BillingWorld::sent())->toBe(['DELETE /v1/subscriptions/sub_1']);
    });

    it('stops the charges when an admin simply changes the plan, too', function () {
        ($this->paying)('stripe');

        BillingWorld::stub('DELETE', '*/v1/subscriptions/sub_1', ['id' => 'sub_1', 'status' => 'canceled']);

        $this->actingAs($this->admin);

        Livewire::test(ListTeams::class)->callAction(TestAction::make('changePlan')->table($this->team), data: ['plan_id' => $this->plans['team']->id]);

        expect(($this->current)()->plan->key)->toBe('team')
            ->and(($this->current)()->gateway)->toBe('manual')
            ->and(BillingWorld::sent())->toBe(['DELETE /v1/subscriptions/sub_1'])
            ->and(auditEntry('admin.workspace.plan_changed'))->not->toBeNull();
    });
});

describe('invoices and payments', function () {
    it('lists issued invoices, never drafts', function () {
        ($this->paying)('chip');

        $issued = Invoice::query()->firstOrFail();
        $draft = Invoice::query()->create(['team_id' => $this->team->id, 'status' => InvoiceStatus::Draft, 'currency' => 'MYR', 'lines' => [], 'gateway' => 'chip']);

        $this->actingAs($this->admin);

        Livewire::test(ListInvoices::class)
            ->assertCanSeeTableRecords([$issued])
            ->assertCanNotSeeTableRecords([$draft])
            ->assertSee('ZN-2026-000001')
            ->assertSee('RM 49.00');
    });

    it('marks an open invoice as paid by hand', function () {
        $subscription = ($this->paying)('chip');
        $subscription->update(['status' => SubscriptionStatus::PastDue, 'grace_ends_at' => now()->addDays(3)]);

        $open = Invoice::query()->create([
            'team_id' => $this->team->id, 'subscription_id' => $subscription->id, 'number' => 'ZN-2026-000002', 'kind' => Invoice::KIND_RENEWAL,
            'status' => InvoiceStatus::Open, 'currency' => 'MYR', 'subtotal_minor' => 4900, 'total_minor' => 4900, 'lines' => [], 'gateway' => 'chip',
            'issued_at' => now(), 'period_start' => now()->addMonthNoOverflow(), 'period_end' => now()->addMonthsNoOverflow(2),
        ]);

        $this->actingAs($this->admin);

        Livewire::test(ListInvoices::class)
            ->callAction(TestAction::make('markPaid')->table($open), data: ['reason' => 'Bank transfer 8 June'])
            ->assertHasNoFormErrors();

        expect($open->fresh()->status)->toBe(InvoiceStatus::Paid)
            ->and($subscription->fresh()->status)->toBe(SubscriptionStatus::Active)
            ->and($subscription->fresh()->current_period_end->equalTo(now()->addMonthsNoOverflow(2)))->toBeTrue()
            ->and(auditEntry('billing.invoice.marked_paid')->actor_id)->toBe($this->admin->id);
    });

    it('finds the failed payments', function () {
        ($this->paying)('chip');

        $paid = Payment::query()->firstOrFail();
        $failed = Payment::query()->create([
            'team_id' => $this->team->id, 'gateway' => 'chip', 'gateway_payment_id' => 'pur_2', 'status' => PaymentStatus::Failed,
            'amount_minor' => 4900, 'currency' => 'MYR', 'failure_code' => 'insufficient_funds', 'failure_message' => 'Insufficient funds',
        ]);

        $this->actingAs($this->admin);

        Livewire::test(ListPayments::class)
            ->assertCanSeeTableRecords([$paid, $failed])
            ->filterTable('failed')
            ->assertCanSeeTableRecords([$failed])
            ->assertCanNotSeeTableRecords([$paid])
            ->assertSee('Insufficient funds');

        expect(PaymentResource::getNavigationBadge())->toBe('1');
    });

    it('refunds part of a payment through its gateway', function () {
        ($this->paying)('chip');

        $payment = Payment::query()->firstOrFail();

        BillingWorld::stub('POST', '*/api/v1/purchases/pur_1/refund/', BillingWorld::chipPurchase('pur_1', 'paid', 4900));

        $this->actingAs($this->admin);

        Livewire::test(ListPayments::class)
            ->callAction(TestAction::make('refund')->table($payment), data: ['amount_minor' => 1900, 'reason' => 'Half the month unused'])
            ->assertHasNoFormErrors();

        Http::assertSent(fn (Request $request) => str_ends_with($request->url(), '/purchases/pur_1/refund/') && $request['amount'] === 1900);

        $entry = auditEntry('billing.payment.refunded');

        expect($payment->fresh()->status)->toBe(PaymentStatus::PartiallyRefunded)
            ->and($payment->fresh()->refunded_minor)->toBe(1900)
            ->and($payment->fresh()->refundableMinor())->toBe(3000)
            ->and($entry->actor_id)->toBe($this->admin->id)
            ->and($entry->changes)->toMatchArray(['amount_minor' => 1900, 'reason' => 'Half the month unused'])
            // The subscription is a separate decision.
            ->and(($this->current)()->status)->toBe(SubscriptionStatus::Active);

        // Never more than what is left.
        Livewire::test(ListPayments::class)
            ->callAction(TestAction::make('refund')->table($payment), data: ['amount_minor' => 3001, 'reason' => 'Too much'])
            ->assertHasFormErrors(['amount_minor']);

        expect($payment->fresh()->refunded_minor)->toBe(1900);
    });
});

it('lets an admin link an existing Stripe price and mark a price as including tax', function () {
    $this->actingAs($this->admin);

    $price = ($this->price)('pro.MYR.month');

    Livewire::test(EditPlan::class, ['record' => $this->plans['pro']->getRouteKey()])
        ->assertSee('Stripe price ID')
        ->assertSee('Amount includes SST');

    $price->update(['stripe_price_id' => 'price_existing', 'tax_inclusive' => true]);

    BillingWorld::stub('POST', '*/v1/customers', ['id' => 'cus_1']);
    BillingWorld::stub('POST', '*/v1/checkout/sessions', ['id' => 'cs_1', 'url' => 'https://checkout.stripe.com/c/cs_1']);

    // No price is made at Stripe: the linked one is used.
    $this->actingAs($this->owner)
        ->post("/settings/workspaces/{$this->team->slug}/billing/subscribe", ['price_id' => $price->id, 'gateway' => 'stripe'], ['X-Inertia' => 'true'])
        ->assertStatus(409);

    Http::assertSent(fn (Request $request) => str_ends_with($request->url(), '/v1/checkout/sessions') && $request['line_items'][0]['price'] === 'price_existing');

    expect(BillingWorld::sent())->toBe(['POST /v1/customers', 'POST /v1/checkout/sessions']);
});
