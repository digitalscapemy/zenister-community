<?php

use App\Billing\Subscriptions;
use App\Enums\InvoiceStatus;
use App\Enums\SubscriptionStatus;
use App\Enums\TeamRole;
use App\Models\BillingCheckout;
use App\Models\BillingCustomer;
use App\Models\Invoice;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Notification;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Feature\Billing\BillingWorld;

/*
| Settings, Plan and billing: what the screen is given, who may open it and
| who may change anything on it.
*/

beforeEach(function () {
    $this->withoutVite();
    $this->travelTo(CarbonImmutable::parse('2026-06-01 09:00:00'));

    BillingWorld::boot();
    Notification::fake();

    $this->plans = BillingWorld::plans();
    [$this->owner, $this->team] = BillingWorld::owner();

    $this->price = fn (string $key) => $this->plans['prices'][$key];
    $this->path = "/settings/workspaces/{$this->team->slug}/billing";

    $this->member = function (TeamRole $role): User {
        $user = User::factory()->create();
        $this->team->members()->attach($user, ['role' => $role->value]);
        $user->switchTeam($this->team);

        return $user;
    };

    // A paid CHIP plan, without going through the gateway.
    $this->paid = fn (string $key = 'pro.MYR.month', array $attributes = []) => tap($this->team->subscriptions()->live()->first())->update([
        'plan_id' => ($this->price)($key)->plan_id,
        'plan_price_id' => ($this->price)($key)->id,
        'gateway' => 'chip',
        'status' => SubscriptionStatus::Active,
        'current_period_start' => now(),
        'current_period_end' => now()->addMonthNoOverflow(),
        ...$attributes,
    ]);
});

it('shows a free workspace its plan, its usage and the plans it can choose', function () {
    $this->actingAs($this->owner)->get($this->path)->assertOk()->assertInertia(fn (Assert $page) => $page
        ->component('settings/billing')
        ->where('workspace.slug', $this->team->slug)
        ->where('canManage', true)
        ->where('subscription.state', 'free')
        ->where('subscription.plan.key', 'free')
        ->where('subscription.is_paid', false)
        ->where('usage.limits.channels.allowed', 3)
        ->where('usage.limits.members.used', 1)
        ->has('plans', 3)
        ->where('plans.0.key', 'free')
        ->where('plans.0.is_current', true)
        ->where('plans.0.prices', [])
        ->where('plans.1.key', 'pro')
        ->where('plans.1.trial_days', 14)
        ->where('plans.1.limits.channels', 10)
        ->where('plans.1.features.inbox', true)
        ->has('plans.1.prices', 4)
        ->where('plans.2.trial_days', null)
        ->where('currencies', ['MYR', 'USD'])
        ->where('currency', 'MYR')
        // MYR goes to CHIP first, with Stripe as the other choice; USD is Stripe only.
        ->where('gateways.MYR.0.key', 'chip')
        ->where('gateways.MYR.1.key', 'stripe')
        ->has('gateways.USD', 1)
        ->where('gateways.USD.0.key', 'stripe')
        ->where('paymentMethod', null)
        ->where('invoices', [])
        ->where('checkout', null));
});

it('offers only the gateways that are set up', function () {
    BillingWorld::boot(stripe: true, chip: false);

    $this->actingAs($this->owner)->get($this->path)->assertInertia(fn (Assert $page) => $page
        ->has('gateways.MYR', 1)
        ->where('gateways.MYR.0.key', 'stripe'));

    BillingWorld::boot(stripe: false, chip: false);

    $this->actingAs($this->owner)->get($this->path)->assertInertia(fn (Assert $page) => $page
        ->where('gateways.MYR', [])
        ->where('gateways.USD', []));

    // Nothing to pay with: checkout says so instead of failing somewhere else.
    $this->actingAs($this->owner)
        ->post("{$this->path}/subscribe", ['price_id' => ($this->price)('pro.MYR.month')->id])
        ->assertSessionHasErrors('gateway');
});

it('never lists a plan that is not public, or a price that is archived', function () {
    $this->plans['team']->update(['is_public' => false]);
    ($this->price)('pro.USD.year')->update(['status' => 'archived']);

    $this->actingAs($this->owner)->get($this->path)->assertInertia(fn (Assert $page) => $page
        ->has('plans', 2)
        ->has('plans.1.prices', 3));

    // And it cannot be bought by sending its id either.
    $this->actingAs($this->owner)
        ->post("{$this->path}/subscribe", ['price_id' => ($this->price)('team.MYR.month')->id, 'gateway' => 'chip'])
        ->assertSessionHasErrors('billing');

    $this->actingAs($this->owner)
        ->postJson("{$this->path}/preview", ['price_id' => ($this->price)('pro.USD.year')->id])
        ->assertStatus(422);

    expect(BillingWorld::sent())->toBe([]);
});

it('shows the states that need attention', function () {
    // Trial.
    $this->actingAs($this->owner)->post("{$this->path}/subscribe", ['price_id' => ($this->price)('pro.MYR.month')->id, 'trial' => true]);

    $this->actingAs($this->owner)->get($this->path)->assertInertia(fn (Assert $page) => $page
        ->where('subscription.state', 'trialing')
        ->where('subscription.plan.key', 'pro')
        ->where('subscription.trial_ends_at', now()->addDays(14)->toIso8601String())
        // No second trial is offered while one runs.
        ->where('plans.1.trial_days', null));

    // Past due, with the invoice that is waiting.
    $subscription = ($this->paid)('pro.MYR.month', ['status' => SubscriptionStatus::PastDue, 'grace_ends_at' => now()->addDays(7), 'next_dunning_at' => now()->addDay()]);

    Invoice::query()->create([
        'team_id' => $this->team->id, 'subscription_id' => $subscription->id, 'number' => 'ZN-2026-000009', 'kind' => Invoice::KIND_RENEWAL,
        'status' => InvoiceStatus::Open, 'currency' => 'MYR', 'subtotal_minor' => 4900, 'total_minor' => 4900, 'lines' => [], 'gateway' => 'chip', 'issued_at' => now(),
    ]);

    $this->actingAs($this->owner)->get($this->path)->assertInertia(fn (Assert $page) => $page
        ->where('subscription.state', 'past_due')
        ->where('subscription.open_invoice.number', 'ZN-2026-000009')
        ->where('subscription.open_invoice.total_minor', 4900)
        ->where('subscription.grace_ends_at', now()->addDays(7)->toIso8601String())
        ->where('subscription.next_retry_at', now()->addDay()->toIso8601String())
        ->has('invoices', 1)
        ->where('invoices.0.status', 'open'));

    // Cancelled, still running.
    $subscription->update(['status' => SubscriptionStatus::Active, 'cancel_at_period_end' => true, 'grace_ends_at' => null]);

    $this->actingAs($this->owner)->get($this->path)->assertInertia(fn (Assert $page) => $page
        ->where('subscription.state', 'canceling')
        ->where('subscription.current_period_end', now()->addMonthNoOverflow()->toIso8601String()));

    // A downgrade waiting for the period end.
    $subscription->update(['cancel_at_period_end' => false, 'plan_id' => $this->plans['team']->id, 'plan_price_id' => ($this->price)('team.MYR.month')->id, 'pending_plan_price_id' => ($this->price)('pro.MYR.month')->id]);

    $this->actingAs($this->owner)->get($this->path)->assertInertia(fn (Assert $page) => $page
        ->where('subscription.state', 'active')
        ->where('subscription.pending.plan', 'Pro')
        ->where('subscription.pending.amount_minor', 4900));
});

it('says what a choice would do before anything happens', function () {
    $preview = fn (string $key, array $input = []) => $this->actingAs($this->owner)
        ->postJson("{$this->path}/preview", ['price_id' => ($this->price)($key)->id, ...$input])
        ->assertOk();

    // From free: checkout, CHIP for MYR unless Stripe is asked for.
    $preview('pro.MYR.month')
        ->assertJsonPath('mode', 'checkout')
        ->assertJsonPath('gateway', 'chip')
        ->assertJsonPath('trial_days', 14)
        ->assertJsonPath('quote.total_minor', 4900)
        ->assertJsonCount(2, 'gateways');

    $preview('pro.MYR.month', ['gateway' => 'stripe'])->assertJsonPath('gateway', 'stripe');
    $preview('pro.USD.month')->assertJsonPath('gateway', 'stripe')->assertJsonCount(1, 'gateways');

    // CHIP cannot take dollars.
    $this->actingAs($this->owner)
        ->postJson("{$this->path}/preview", ['price_id' => ($this->price)('pro.USD.month')->id, 'gateway' => 'chip'])
        ->assertStatus(422)
        ->assertJsonValidationErrors('gateway');

    // On a paid plan, halfway through the month.
    ($this->paid)('pro.MYR.month');
    $this->travel(15)->days();

    $preview('team.MYR.month')
        ->assertJsonPath('mode', 'upgrade')
        ->assertJsonPath('from_plan', 'Pro')
        ->assertJsonPath('quote.total_minor', 2500)
        ->assertJsonPath('credit_minor', 2450)
        ->assertJsonPath('charge_minor', 4950)
        // No card saved: the difference is paid on CHIP's page.
        ->assertJsonPath('redirects', true)
        ->assertJsonPath('estimate', false);

    BillingCustomer::for($this->team)->forceFill(['chip_token' => 'pur_1'])->save();
    $preview('team.MYR.month')->assertJsonPath('redirects', false);

    ($this->paid)('team.MYR.month', ['current_period_start' => now()->subDays(15), 'current_period_end' => now()->addDays(15)]);

    $preview('pro.MYR.month')
        ->assertJsonPath('mode', 'downgrade')
        ->assertJsonPath('quote', null)
        ->assertJsonPath('effective_at', now()->addDays(15)->toIso8601String());

    expect(BillingWorld::sent())->toBe([]);
});

it('lets an admin look but not change anything', function () {
    $admin = ($this->member)(TeamRole::Admin);

    $this->actingAs($admin)->get($this->path)->assertOk()->assertInertia(fn (Assert $page) => $page->where('canManage', false));

    foreach ([
        ['post', 'preview', ['price_id' => ($this->price)('pro.MYR.month')->id]],
        ['post', 'subscribe', ['price_id' => ($this->price)('pro.MYR.month')->id, 'trial' => true]],
        ['delete', 'change', []],
        ['post', 'cancel', []],
        ['post', 'resume', []],
        ['post', 'coupon', ['code' => 'X']],
        ['patch', 'details', ['legal_name' => 'Hijack Sdn Bhd']],
        ['post', 'payment-method', []],
        ['post', 'pay', []],
        ['post', 'portal', []],
    ] as [$method, $action, $data]) {
        $this->actingAs($admin)->{$method}("{$this->path}/{$action}", $data)->assertForbidden();
    }

    expect(app(Subscriptions::class)->current($this->team)->plan->key)->toBe('free')
        ->and(BillingCustomer::for($this->team)->legal_name)->toBeNull();
});

it('is closed to every other role, and to people outside the workspace', function (TeamRole $role) {
    $this->actingAs(($this->member)($role))->get($this->path)->assertForbidden();
})->with([TeamRole::Editor, TeamRole::Contributor, TeamRole::Viewer]);

it('is closed to strangers and to guests', function () {
    $this->actingAs(User::factory()->create())->get($this->path)->assertForbidden();

    auth()->logout();
    $this->get($this->path)->assertRedirect(route('login'));
});

it('saves who the invoices are made out to', function () {
    $this->actingAs($this->owner)
        ->patch("{$this->path}/details", ['legal_name' => ' Kopi Tanjung Sdn Bhd ', 'email' => 'accounts@kopi.test', 'address_line1' => '1 Jalan Tanjung', 'city' => 'George Town', 'postcode' => '10200', 'country' => 'my', 'tax_id' => 'C1234567890'])
        ->assertRedirect($this->path)
        ->assertSessionHasNoErrors();

    $customer = BillingCustomer::for($this->team);

    expect($customer->legal_name)->toBe('Kopi Tanjung Sdn Bhd')
        ->and($customer->country)->toBe('MY')
        ->and($customer->address_line2)->toBeNull();

    // The log says which fields changed, not what they hold.
    $entry = auditEntry('billing.details.updated');

    expect($entry->changes['fields_changed'])->toContain('legal_name', 'country')
        ->and(json_encode($entry->changes))->not->toContain('Kopi Tanjung');

    $this->actingAs($this->owner)
        ->patch("{$this->path}/details", ['country' => 'Malaysia', 'email' => 'not-an-email'])
        ->assertSessionHasErrors(['country', 'email']);
});

it('shows an invoice to its own workspace only', function () {
    $invoice = Invoice::query()->create([
        'team_id' => $this->team->id, 'number' => 'ZN-2026-000001', 'kind' => Invoice::KIND_SUBSCRIPTION, 'status' => InvoiceStatus::Paid,
        'currency' => 'MYR', 'subtotal_minor' => 4900, 'total_minor' => 4900, 'lines' => [['description' => 'Pro plan, monthly', 'amount_minor' => 4900]],
        'gateway' => 'chip', 'issued_at' => now(), 'paid_at' => now(),
        'billing_snapshot' => ['seller' => ['name' => 'Zenister'], 'buyer' => ['name' => 'Kopi Tanjung Sdn Bhd'], 'tax_label' => 'SST'],
    ]);

    $draft = Invoice::query()->create(['team_id' => $this->team->id, 'status' => InvoiceStatus::Draft, 'currency' => 'MYR', 'lines' => [], 'gateway' => 'chip']);

    $this->actingAs($this->owner)->get("{$this->path}/invoices/{$invoice->id}")
        ->assertOk()
        ->assertSee('ZN-2026-000001')
        ->assertSee('Kopi Tanjung Sdn Bhd')
        ->assertSee('Pro plan, monthly')
        ->assertSee('RM 49.00')
        ->assertSee('Print or save as PDF');

    // An admin of the workspace may read it; a draft is nobody's invoice yet.
    $this->actingAs(($this->member)(TeamRole::Admin))->get("{$this->path}/invoices/{$invoice->id}")->assertOk();
    $this->actingAs($this->owner)->get("{$this->path}/invoices/{$draft->id}")->assertNotFound();
    $this->actingAs($this->owner)->get("{$this->path}/invoices/not-an-id")->assertNotFound();

    // Another workspace, even with the right id.
    [$stranger, $other] = BillingWorld::owner();

    $this->actingAs($stranger)->get("/settings/workspaces/{$other->slug}/billing/invoices/{$invoice->id}")->assertNotFound();
    $this->actingAs($stranger)->get("{$this->path}/invoices/{$invoice->id}")->assertForbidden();

    // The superadmin page is for superadmins.
    $this->actingAs($this->owner)->get("/billing/invoices/{$invoice->id}")->assertForbidden();
    $this->actingAs(superadmin())->get("/billing/invoices/{$invoice->id}")->assertOk()->assertSee('ZN-2026-000001');
});

it('only follows a checkout of its own workspace on the way back', function () {
    [$stranger, $other] = BillingWorld::owner();

    $checkout = BillingCheckout::query()->create([
        'team_id' => $other->id, 'gateway' => 'chip', 'kind' => BillingCheckout::KIND_SUBSCRIBE, 'status' => BillingCheckout::PENDING,
        'gateway_reference' => 'pur_other', 'amount_minor' => 4900, 'currency' => 'MYR',
    ]);

    $this->actingAs($this->owner)->get("{$this->path}/back/{$checkout->id}?state=cancelled")->assertNotFound();
    $this->actingAs($this->owner)->get("{$this->path}?checkout={$checkout->id}")->assertInertia(fn (Assert $page) => $page->where('checkout', null));

    expect($checkout->fresh()->status)->toBe(BillingCheckout::PENDING)
        ->and(BillingWorld::sent())->toBe([]);
});

it('says so when there is nothing to cancel, resume or pay', function () {
    $this->actingAs($this->owner)->post("{$this->path}/cancel")->assertSessionHasErrors('billing');
    $this->actingAs($this->owner)->post("{$this->path}/resume")->assertSessionHasErrors('billing');
    $this->actingAs($this->owner)->post("{$this->path}/pay")->assertSessionHasErrors('billing');
    $this->actingAs($this->owner)->post("{$this->path}/payment-method")->assertSessionHasErrors('billing');

    expect(app(Subscriptions::class)->current($this->team)->plan->key)->toBe('free')
        ->and($this->team->subscriptions()->count())->toBe(1);
});

it('has a Plan & billing tab for people who may open it', function () {
    expect($this->owner->teamPermissionValues($this->team))->toContain('billing:view', 'billing:manage')
        ->and(($this->member)(TeamRole::Admin)->teamPermissionValues($this->team))->toContain('billing:view')->not->toContain('billing:manage')
        ->and(($this->member)(TeamRole::Editor)->teamPermissionValues($this->team))->not->toContain('billing:view');
});
