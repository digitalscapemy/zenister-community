<?php

use App\Billing\Data\GatewayEvent;
use App\Billing\Exceptions\BillingException;
use App\Billing\GatewayEvents;
use App\Billing\Subscriptions;
use App\Enums\InvoiceStatus;
use App\Enums\SubscriptionStatus;
use App\Filament\Resources\BillingEvents\BillingEventResource;
use App\Filament\Resources\BillingEvents\Pages\ListBillingEvents;
use App\Models\BillingCheckout;
use App\Models\BillingEvent;
use App\Models\Invoice;
use App\Models\Payment;
use Carbon\CarbonImmutable;
use Filament\Actions\Testing\TestAction;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Notification;
use Livewire\Livewire;
use Tests\Feature\Billing\BillingWorld;

/*
| /admin, Gateway events: the log of what Stripe and CHIP sent, and running
| an event again when it failed the first time.
*/

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2026-06-01 09:00:00'));

    BillingWorld::boot();
    Notification::fake();

    $this->plans = BillingWorld::plans();
    [$this->owner, $this->team] = BillingWorld::owner();
    $this->admin = superadmin();

    $this->event = fn (array $attributes = []): BillingEvent => BillingEvent::query()->create([
        'gateway' => 'stripe', 'event_id' => 'evt_'.fake()->unique()->lexify('????????'), 'type' => 'invoice.paid',
        'kind' => GatewayEvent::PAYMENT_SUCCEEDED, 'status' => BillingEvent::PROCESSED, 'attempts' => 1,
        'payload' => ['data' => ['payment_id' => 'pi_1'], 'object' => ['id' => 'in_1']], 'occurred_at' => now(), 'processed_at' => now(),
        ...$attributes,
    ]);

    // The owner goes to CHIP's page for Pro; CHIP then says it was paid, but applying it blows up.
    $this->failedPayment = function (): BillingEvent {
        BillingWorld::stub('POST', '*/api/v1/purchases/', fn (Request $request) => [
            'id' => 'pur_1', 'status' => 'created', 'client_id' => 'client-1', 'checkout_url' => 'https://gate.chip-in.asia/p/pur_1/',
        ]);

        $this->actingAs($this->owner)
            ->post("/settings/workspaces/{$this->team->slug}/billing/subscribe", ['price_id' => $this->plans['prices']['pro.MYR.month']->id, 'gateway' => 'chip'], ['X-Inertia' => 'true'])
            ->assertStatus(409);

        $checkout = BillingCheckout::query()->where('status', BillingCheckout::PENDING)->firstOrFail();

        $this->partialMock(Subscriptions::class, fn ($mock) => $mock->shouldReceive('handle')->once()->andThrow(new RuntimeException('The database went away.')));
        app()->forgetInstance(GatewayEvents::class);

        $this->withoutExceptionHandling(['RuntimeException']);
        BillingWorld::chip(BillingWorld::chipPurchase('pur_1', 'paid', $checkout->amount_minor))->assertStatus(500);

        // The fault is fixed.
        app()->forgetInstance(Subscriptions::class);
        app()->forgetInstance(GatewayEvents::class);

        return BillingEvent::query()->where('gateway', 'chip')->firstOrFail();
    };
});

it('is for superadmins', function () {
    $this->actingAs($this->owner)->get('/admin/gateway-events')->assertForbidden();
    $this->actingAs($this->admin)->get('/admin/gateway-events')->assertOk();
});

it('lists what the gateways sent and filters by gateway, status and type', function () {
    $paid = ($this->event)();
    $failed = ($this->event)(['gateway' => 'chip', 'type' => 'purchase.paid', 'status' => BillingEvent::FAILED, 'error' => 'RuntimeException: The database went away.']);
    $ignored = ($this->event)(['type' => 'customer.created', 'kind' => GatewayEvent::IGNORED, 'status' => BillingEvent::IGNORED]);

    $list = fn () => Livewire::actingAs($this->admin)->test(ListBillingEvents::class);

    $list()
        ->assertCanSeeTableRecords([$paid, $failed, $ignored])
        ->assertSee('purchase.paid')
        ->assertSee('The database went away.')
        ->assertSee('Not used by billing');

    $list()->filterTable('gateway', 'chip')->assertCanSeeTableRecords([$failed])->assertCanNotSeeTableRecords([$paid, $ignored]);
    $list()->filterTable('status', BillingEvent::IGNORED)->assertCanSeeTableRecords([$ignored])->assertCanNotSeeTableRecords([$paid, $failed]);
    $list()->filterTable('type', 'invoice.paid')->assertCanSeeTableRecords([$paid])->assertCanNotSeeTableRecords([$failed, $ignored]);
    $list()->searchTable('customer.created')->assertCanSeeTableRecords([$ignored])->assertCanNotSeeTableRecords([$paid, $failed]);

    // The number of failed events sits on the navigation item.
    expect(BillingEventResource::getNavigationBadge())->toBe('1');

    $failed->update(['status' => BillingEvent::PROCESSED]);

    expect(BillingEventResource::getNavigationBadge())->toBeNull();
});

it('shows the payload that was kept', function () {
    $event = ($this->event)(['payload' => ['data' => ['payment_id' => 'pi_42', 'amount_minor' => 4900], 'object' => ['id' => 'in_42', 'status' => 'paid']]]);

    Livewire::actingAs($this->admin)->test(ListBillingEvents::class)
        ->mountAction(TestAction::make('view')->table($event))
        ->assertMountedActionModalSee(['pi_42', 'in_42', 'Card details and the token of a saved card are never stored.']);
});

it('offers to run again only what was not applied and is something billing acts on', function () {
    $processed = ($this->event)();
    $failed = ($this->event)(['status' => BillingEvent::FAILED]);
    $skipped = ($this->event)(['status' => BillingEvent::IGNORED]);
    $received = ($this->event)(['status' => BillingEvent::RECEIVED]);
    $notUsed = ($this->event)(['kind' => GatewayEvent::IGNORED, 'status' => BillingEvent::IGNORED]);

    Livewire::actingAs($this->admin)->test(ListBillingEvents::class)
        ->assertActionHidden(TestAction::make('reprocess')->table($processed))
        ->assertActionHidden(TestAction::make('reprocess')->table($notUsed))
        ->assertActionVisible(TestAction::make('reprocess')->table($failed))
        ->assertActionVisible(TestAction::make('reprocess')->table($skipped))
        ->assertActionVisible(TestAction::make('reprocess')->table($received));

    expect(fn () => app(GatewayEvents::class)->reprocess($processed))->toThrow(BillingException::class, 'applied already')
        ->and(fn () => app(GatewayEvents::class)->reprocess($notUsed))->toThrow(BillingException::class, 'does not act');
});

it('applies a failed payment event when an admin runs it again', function () {
    $event = ($this->failedPayment)();

    // Stored before anything was done with it, without the card or its token.
    expect($event->status)->toBe(BillingEvent::FAILED)
        ->and($event->attempts)->toBe(1)
        ->and($event->error)->toContain('The database went away.')
        ->and($event->payload['data'])->not->toHaveKeys(['token', 'method'])
        ->and(app(Subscriptions::class)->current($this->team)->plan->key)->toBe('free');

    Livewire::actingAs($this->admin)->test(ListBillingEvents::class)
        ->callAction(TestAction::make('reprocess')->table($event))
        ->assertNotified('Event applied');

    $subscription = app(Subscriptions::class)->current($this->team);
    $event->refresh();

    expect($event->status)->toBe(BillingEvent::PROCESSED)
        ->and($event->attempts)->toBe(2)
        ->and($event->error)->toBeNull()
        ->and($subscription->plan->key)->toBe('pro')
        ->and($subscription->gateway)->toBe('chip')
        ->and($subscription->status)->toBe(SubscriptionStatus::Active)
        ->and(Invoice::query()->where('status', InvoiceStatus::Paid->value)->count())->toBe(1)
        ->and(Payment::query()->where('gateway_payment_id', 'pur_1')->count())->toBe(1);

    $entry = auditEntry('admin.billing_event.reprocessed');

    expect($entry?->actor_id)->toBe($this->admin->id)
        ->and($entry->changes)->toMatchArray(['gateway' => 'chip', 'type' => 'purchase.paid', 'result' => BillingEvent::PROCESSED]);

    // Applied once: it is not offered again, and CHIP repeating it changes nothing.
    Livewire::actingAs($this->admin)->test(ListBillingEvents::class)
        ->assertActionHidden(TestAction::make('reprocess')->table($event));

    BillingWorld::chip(BillingWorld::chipPurchase('pur_1', 'paid', 4900))->assertOk();

    expect(Invoice::query()->where('status', InvoiceStatus::Paid->value)->count())->toBe(1)
        ->and($event->fresh()->attempts)->toBe(2);
});

it('says so when there is nothing to do, and keeps the event for another try', function () {
    // A payment for a purchase Zenister never made.
    $event = ($this->event)([
        'gateway' => 'chip', 'event_id' => 'purchase.paid:pur_unknown:paid', 'type' => 'purchase.paid', 'status' => BillingEvent::FAILED, 'error' => 'Old failure',
        'payload' => ['data' => ['payment_id' => 'pur_unknown', 'amount_minor' => 4900, 'currency' => 'MYR', 'checkout_ref' => 'pur_unknown'], 'object' => ['id' => 'pur_unknown']],
    ]);

    Livewire::actingAs($this->admin)->test(ListBillingEvents::class)
        ->callAction(TestAction::make('reprocess')->table($event))
        ->assertNotified('Nothing to do');

    expect($event->fresh()->status)->toBe(BillingEvent::IGNORED)
        ->and($event->fresh()->error)->toBeNull()
        ->and(app(GatewayEvents::class)->canReprocess($event->fresh()))->toBeTrue();
});

it('keeps a failure that fails again as failed', function () {
    $event = ($this->event)(['status' => BillingEvent::FAILED, 'error' => 'Old failure']);

    $this->partialMock(Subscriptions::class, fn ($mock) => $mock->shouldReceive('handle')->once()->andThrow(new RuntimeException('Still broken.')));
    app()->forgetInstance(GatewayEvents::class);

    Livewire::actingAs($this->admin)->test(ListBillingEvents::class)
        ->callAction(TestAction::make('reprocess')->table($event))
        ->assertNotified('It failed again');

    expect($event->fresh()->status)->toBe(BillingEvent::FAILED)
        ->and($event->fresh()->attempts)->toBe(2)
        ->and($event->fresh()->error)->toContain('Still broken.')
        ->and(auditEntry('admin.billing_event.reprocessed')->changes['result'])->toBe(BillingEvent::FAILED);
});
