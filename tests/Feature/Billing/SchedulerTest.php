<?php

use App\Billing\Subscriptions;
use App\Enums\SubscriptionStatus;
use App\Models\BillingEvent;
use Carbon\CarbonImmutable;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Tests\Feature\Billing\BillingWorld;

/*
| `billing:run` is billing's clock. It is on the schedule, safe to run with
| nothing to do, and it tidies up after workspaces that are gone.
*/

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2026-06-01 09:00:00'));

    BillingWorld::boot();
    Notification::fake();
});

it('is on the schedule, every five minutes', function () {
    $event = collect(app(Schedule::class)->events())->first(fn ($event) => str_contains((string) $event->command, 'billing:run'));

    expect($event)->not->toBeNull()
        ->and($event->expression)->toBe('*/5 * * * *')
        ->and($event->withoutOverlapping)->toBeTrue();
});

it('does nothing, and calls nobody, when nothing is due', function () {
    BillingWorld::plans();
    BillingWorld::owner();

    $this->artisan('billing:run')
        ->expectsOutputToContain('renewed: 0')
        ->assertSuccessful();

    expect(BillingWorld::sent())->toBe([]);
    Notification::assertNothingSent();
});

it('stops the subscription of a workspace that was deleted', function () {
    $plans = BillingWorld::plans();
    [, $team] = BillingWorld::owner();

    $subscription = tap($team->subscriptions()->live()->first())->update([
        'plan_id' => $plans['pro']->id,
        'plan_price_id' => $plans['prices']['pro.USD.month']->id,
        'gateway' => 'stripe',
        'gateway_subscription_id' => 'sub_1',
        'status' => SubscriptionStatus::Active,
        'current_period_start' => now(),
        'current_period_end' => now()->addMonthNoOverflow(),
    ]);

    $team->delete();

    BillingWorld::stub('DELETE', '*/v1/subscriptions/sub_1', ['id' => 'sub_1', 'status' => 'canceled']);

    $this->artisan('billing:run')->assertSuccessful();

    expect($subscription->fresh()->status)->toBe(SubscriptionStatus::Canceled)
        ->and($subscription->fresh()->cancel_reason)->toBe('Workspace deleted')
        ->and(BillingWorld::sent())->toBe(['DELETE /v1/subscriptions/sub_1']);

    // Once: the next run finds nothing left to stop.
    $this->artisan('billing:run')->assertSuccessful();

    expect(BillingWorld::sent())->toHaveCount(1);
});

it('keeps card details and tokens out of the stored events', function () {
    $plans = BillingWorld::plans();
    [$owner, $team] = BillingWorld::owner();

    BillingWorld::stub('POST', '*/api/v1/purchases/', ['id' => 'pur_1', 'status' => 'created', 'client_id' => 'client-1', 'checkout_url' => 'https://gate.chip-in.asia/p/pur_1/']);

    $this->actingAs($owner)
        ->post("/settings/workspaces/{$team->slug}/billing/subscribe", ['price_id' => $plans['prices']['pro.MYR.month']->id, 'gateway' => 'chip'], ['X-Inertia' => 'true'])
        ->assertStatus(409);

    BillingWorld::chip(BillingWorld::chipPurchase('pur_1', 'paid', 4900))->assertOk();

    $stored = (string) json_encode(BillingEvent::query()->firstOrFail()->payload);

    expect(app(Subscriptions::class)->current($team)->plan->key)->toBe('pro')
        ->and($stored)->not->toContain('411111')
        ->and($stored)->not->toContain('1111')
        ->and($stored)->not->toContain('masked_pan')
        ->and($stored)->not->toContain('"token"');

    // Nor is any key sent anywhere but in the Authorization header.
    Http::assertSent(fn ($request) => ! str_contains($request->body(), 'chip-test-key') && ! str_contains($request->url(), 'chip-test-key'));
});
