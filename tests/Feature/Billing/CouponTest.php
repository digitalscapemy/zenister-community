<?php

use App\Billing\Coupons;
use App\Billing\Exceptions\BillingException;
use App\Billing\Subscriptions;
use App\Models\BillingCheckout;
use App\Models\Coupon;
use App\Models\CouponRedemption;
use App\Models\Invoice;
use App\Models\Subscription;
use Carbon\CarbonImmutable;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Tests\Feature\Billing\BillingWorld;

/*
| Coupons: a percentage or a fixed amount; for one invoice, some months, or
| for good; limited in how often and on which plans they can be used.
*/

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2026-06-01 09:00:00'));

    BillingWorld::boot();
    Notification::fake();

    $this->plans = BillingWorld::plans();
    [$this->owner, $this->team] = BillingWorld::owner();

    $this->price = fn (string $key) => $this->plans['prices'][$key];
    $this->current = fn (): ?Subscription => app(Subscriptions::class)->current($this->team);
    $this->billing = fn (string $path): string => "/settings/workspaces/{$this->team->slug}/billing/{$path}";

    $this->coupon = fn (array $attributes = []): Coupon => Coupon::query()->create([
        'code' => 'SAVE', 'name' => 'Save', 'percent_off' => '50.00', 'duration' => Coupon::ONCE, ...$attributes,
    ]);

    $this->purchases = 0;
    BillingWorld::stub('POST', '*/api/v1/purchases/', function () {
        $id = 'pur_'.(++$this->purchases);

        return ['id' => $id, 'status' => 'created', 'client_id' => 'client-1', 'checkout_url' => "https://gate.chip-in.asia/p/{$id}/"];
    });
    BillingWorld::stub('POST', '*/api/v1/purchases/*/charge/', function (Request $request) {
        $id = explode('/', (string) parse_url($request->url(), PHP_URL_PATH))[4];

        return BillingWorld::chipPurchase($id, 'paid', ($this->asked)(), ['is_recurring_token' => false]);
    });

    $this->asked = fn (): int => (int) Http::recorded()->map(fn (array $pair) => $pair[0])
        ->last(fn (Request $sent) => str_ends_with($sent->url(), '/purchases/'))['purchase']['products'][0]['price'];

    // Subscribe through CHIP with a coupon code, paying whatever was asked.
    $this->subscribe = function (?string $code, string $key = 'pro.MYR.month'): Subscription {
        $this->actingAs($this->owner)
            ->post(($this->billing)('subscribe'), ['price_id' => ($this->price)($key)->id, 'gateway' => 'chip', 'coupon' => $code], ['X-Inertia' => 'true'])
            ->assertStatus(409);

        $checkout = BillingCheckout::query()->where('status', BillingCheckout::PENDING)->firstOrFail();

        BillingWorld::chip(BillingWorld::chipPurchase((string) $checkout->gateway_reference, 'paid', $checkout->amount_minor))->assertOk();

        return ($this->current)();
    };

    $this->renew = function (): int {
        $this->travelTo(($this->current)()->current_period_end->addMinute());
        $this->artisan('billing:run')->assertSuccessful();

        return ($this->asked)();
    };
});

it('takes a percentage or a fixed amount off, never more than the amount', function () {
    $percent = new Coupon(['percent_off' => '12.50']);
    $fixed = new Coupon(['amount_off_minor' => 1000, 'currency' => 'MYR']);

    expect($percent->discountOn(4900))->toBe(613) // 612.5 goes up
        ->and($percent->discountOn(0))->toBe(0)
        ->and($fixed->discountOn(4900))->toBe(1000)
        ->and($fixed->discountOn(600))->toBe(600)
        ->and((new Coupon(['percent_off' => '100.00']))->discountOn(4900))->toBe(4900);
});

it('says what it gives in words', function () {
    expect((new Coupon(['percent_off' => '20.00', 'duration' => 'repeating', 'duration_months' => 3]))->describe())->toBe('20% off for 3 months')
        ->and((new Coupon(['amount_off_minor' => 1000, 'currency' => 'MYR', 'duration' => 'once']))->describe())->toBe('RM 10.00 off the first invoice')
        ->and((new Coupon(['percent_off' => '12.50', 'duration' => 'forever']))->describe())->toBe('12.5% off every invoice');
});

it('finds a code whatever its case', function () {
    ($this->coupon)(['code' => 'Welcome-10']);

    expect(Coupon::findByCode(' welcome-10 ')?->code)->toBe('WELCOME-10');
});

it('refuses a code that cannot be used', function (array $attributes, string $message) {
    ($this->coupon)($attributes);

    expect(fn () => app(Coupons::class)->resolve('save', $this->team, ($this->price)('pro.MYR.month')))
        ->toThrow(BillingException::class, $message);
})->with([
    'archived' => [['status' => 'archived'], 'not valid'],
    'not started' => [['starts_at' => '2026-07-01 00:00:00'], 'cannot be used yet'],
    'expired' => [['expires_at' => '2026-05-31 00:00:00'], 'expired'],
    'used up' => [['max_redemptions' => 2, 'times_redeemed' => 2], 'as many times as it allows'],
    'another currency' => [['percent_off' => null, 'amount_off_minor' => 1000, 'currency' => 'USD'], 'only applies to prices in USD'],
]);

it('refuses an unknown code and a code for another plan', function () {
    expect(fn () => app(Coupons::class)->resolve('nope', $this->team, ($this->price)('pro.MYR.month')))->toThrow(BillingException::class, 'not valid');

    ($this->coupon)(['plan_ids' => [$this->plans['team']->id]]);

    expect(fn () => app(Coupons::class)->resolve('SAVE', $this->team, ($this->price)('pro.MYR.month')))->toThrow(BillingException::class, 'does not apply to the Pro plan');
    expect(app(Coupons::class)->resolve('SAVE', $this->team, ($this->price)('team.MYR.month'))->code)->toBe('SAVE');
});

it('shows the discount before checkout, and the reason when a code is refused', function () {
    ($this->coupon)();

    $preview = fn (string $code) => $this->actingAs($this->owner)
        ->postJson(($this->billing)('preview'), ['price_id' => ($this->price)('pro.MYR.month')->id, 'coupon' => $code])
        ->assertOk();

    $preview('save')
        ->assertJsonPath('mode', 'checkout')
        ->assertJsonPath('quote.subtotal_minor', 4900)
        ->assertJsonPath('quote.discount_minor', 2450)
        ->assertJsonPath('quote.total_minor', 2450)
        ->assertJsonPath('quote.coupon.code', 'SAVE')
        ->assertJsonPath('coupon_error', null);

    $preview('WRONG')
        ->assertJsonPath('quote.total_minor', 4900)
        ->assertJsonPath('coupon_error', 'This coupon code is not valid.');
});

it('does not start checkout with a code that is refused', function () {
    $this->actingAs($this->owner)
        ->post(($this->billing)('subscribe'), ['price_id' => ($this->price)('pro.MYR.month')->id, 'gateway' => 'chip', 'coupon' => 'WRONG'])
        ->assertSessionHasErrors('coupon');

    expect(BillingCheckout::query()->count())->toBe(0)->and(BillingWorld::sent())->toBe([]);
});

it('discounts the first invoice only when the coupon is for once', function () {
    $coupon = ($this->coupon)();

    $subscription = ($this->subscribe)('SAVE');

    expect(($this->asked)())->toBe(2450)
        ->and(Invoice::query()->value('discount_minor'))->toBe(2450)
        ->and(Invoice::query()->value('coupon_id'))->toBe($coupon->id)
        ->and($subscription->coupon_id)->toBeNull()
        ->and($coupon->fresh()->times_redeemed)->toBe(1)
        ->and(CouponRedemption::query()->where('team_id', $this->team->id)->count())->toBe(1);

    expect(($this->renew)())->toBe(4900);
});

it('discounts for as many months as a repeating coupon says', function () {
    ($this->coupon)(['percent_off' => '20.00', 'duration' => Coupon::REPEATING, 'duration_months' => 2]);

    $subscription = ($this->subscribe)('SAVE');

    expect(($this->asked)())->toBe(3920)
        ->and($subscription->coupon_id)->not->toBeNull()
        ->and($subscription->coupon_ends_at->equalTo(now()->addMonthsNoOverflow(2)))->toBeTrue();

    // The second month still has it, the third does not.
    expect(($this->renew)())->toBe(3920)
        ->and(($this->renew)())->toBe(4900)
        ->and(Invoice::query()->where('discount_minor', '>', 0)->count())->toBe(2);
});

it('discounts every invoice when the coupon is for good', function () {
    ($this->coupon)(['percent_off' => null, 'amount_off_minor' => 1000, 'currency' => 'MYR', 'duration' => Coupon::FOREVER]);

    ($this->subscribe)('SAVE');

    expect(($this->asked)())->toBe(3900)
        ->and(($this->renew)())->toBe(3900)
        ->and(($this->renew)())->toBe(3900);
});

it('discounts before tax', function () {
    config(['billing.tax.rate' => '8']);
    ($this->coupon)();

    ($this->subscribe)('SAVE');

    // (49.00 - 24.50) + 8% of 24.50.
    expect(($this->asked)())->toBe(2646)
        ->and(Invoice::query()->value('tax_minor'))->toBe(196);
});

it('starts the plan without a payment when the coupon covers everything', function () {
    ($this->coupon)(['percent_off' => '100.00']);

    $this->actingAs($this->owner)
        ->post(($this->billing)('subscribe'), ['price_id' => ($this->price)('pro.MYR.month')->id, 'gateway' => 'chip', 'coupon' => 'SAVE'])
        ->assertRedirect()
        ->assertSessionHasNoErrors();

    $invoice = Invoice::query()->firstOrFail();

    expect(($this->current)()->plan->key)->toBe('pro')
        ->and(($this->current)()->gateway)->toBe('chip')
        ->and($invoice->total_minor)->toBe(0)
        ->and($invoice->number)->toBe('ZN-2026-000001')
        ->and(BillingWorld::sent())->toBe([]);
    Notification::assertNothingSent();
});

it('lets a workspace use a coupon once, and stops at the redemption limit', function () {
    $coupon = ($this->coupon)(['max_redemptions' => 1]);

    ($this->subscribe)('SAVE');

    // The same workspace, later.
    expect(fn () => app(Coupons::class)->resolve('SAVE', $this->team, ($this->price)('team.MYR.month')))->toThrow(BillingException::class, 'already used');

    // Another workspace: the one use is gone.
    [, $other] = BillingWorld::owner();

    expect(fn () => app(Coupons::class)->resolve('SAVE', $other, ($this->price)('pro.MYR.month')))->toThrow(BillingException::class, 'as many times as it allows')
        ->and(app(Coupons::class)->redeem($coupon->fresh(), $other))->toBeFalse()
        ->and($coupon->fresh()->times_redeemed)->toBe(1);

    // Counting the same workspace twice changes nothing.
    expect(app(Coupons::class)->redeem($coupon->fresh(), $this->team))->toBeTrue()
        ->and($coupon->fresh()->times_redeemed)->toBe(1);
});

it('puts a coupon on a running plan, from the next invoice on', function () {
    ($this->coupon)(['percent_off' => '10.00', 'duration' => Coupon::REPEATING, 'duration_months' => 1]);

    ($this->subscribe)(null);

    expect(($this->asked)())->toBe(4900);

    $this->actingAs($this->owner)->post(($this->billing)('coupon'), ['code' => 'save'])->assertSessionHasNoErrors();

    expect(($this->current)()->coupon?->code)->toBe('SAVE')
        ->and(auditEntry('billing.coupon.applied'))->not->toBeNull();

    // A second code on top is refused.
    Coupon::query()->create(['code' => 'MORE', 'name' => 'More', 'percent_off' => '5.00', 'duration' => Coupon::FOREVER]);
    $this->actingAs($this->owner)->post(($this->billing)('coupon'), ['code' => 'MORE'])->assertSessionHasErrors('coupon');

    expect(($this->renew)())->toBe(4410)
        ->and(($this->renew)())->toBe(4900);
});

it('asks for the code at checkout while there is no paid plan', function () {
    ($this->coupon)();

    $this->actingAs($this->owner)->post(($this->billing)('coupon'), ['code' => 'SAVE'])->assertSessionHasErrors('coupon');

    expect(Coupon::query()->value('times_redeemed'))->toBe(0);
});
