<?php

use App\Billing\Data\PlanChange;
use App\Billing\Data\Quote;
use App\Billing\Exceptions\BillingException;
use App\Billing\Money;
use App\Billing\Proration;
use App\Billing\Subscriptions;
use App\Billing\Tax;
use App\Enums\SubscriptionStatus;
use App\Models\BillingCustomer;
use App\Models\Coupon;
use App\Models\Subscription;
use Carbon\CarbonImmutable;
use Tests\Feature\Billing\BillingWorld;

/*
| The sums: money in minor units, tax, quotes, and what a plan change in the
| middle of a period costs. No gateway is involved in any of this.
*/

function period(string $start, string $end): array
{
    return [CarbonImmutable::parse($start), CarbonImmutable::parse($end)];
}

it('formats minor units as money', function () {
    expect(Money::format(4900, 'MYR'))->toBe('RM 49.00')
        ->and(Money::format(1234567, 'USD'))->toBe('$12,345.67')
        ->and(Money::format(5, 'myr'))->toBe('RM 0.05')
        ->and(Money::format(-250, 'USD'))->toBe('-$2.50')
        ->and(Money::format(100, 'EUR'))->toBe('EUR 1.00');
});

it('reads a percentage as basis points without floats', function () {
    expect(Money::percentToBasisPoints('8'))->toBe(800)
        ->and(Money::percentToBasisPoints('8.5'))->toBe(850)
        ->and(Money::percentToBasisPoints(6))->toBe(600)
        ->and(Money::percentToBasisPoints('12.345'))->toBe(1234)
        ->and(Money::percentToBasisPoints(''))->toBe(0)
        ->and(Money::percentToBasisPoints('abc'))->toBe(0)
        ->and(Money::percentToBasisPoints(null))->toBe(0);
});

it('rounds half up', function () {
    // 8% of RM 0.31 is 2.48 sen; of RM 0.44 is 3.52 sen; of RM 0.25 is exactly 2 sen.
    expect(Money::basisPoints(31, 800))->toBe(2)
        ->and(Money::basisPoints(44, 800))->toBe(4)
        ->and(Money::basisPoints(25, 800))->toBe(2)
        // Exactly half a sen goes up.
        ->and(Money::ratio(1, 1, 2))->toBe(1)
        ->and(Money::ratio(3, 1, 2))->toBe(2);
});

it('adds tax on top, or takes it out of an inclusive price', function () {
    expect(Tax::on(4900, 800, false))->toBe(['tax' => 392, 'total' => 5292])
        // RM 49.00 with 8% inside: 49.00 / 1.08 = 45.37, so 3.63 is tax.
        ->and(Tax::on(4900, 800, true))->toBe(['tax' => 363, 'total' => 4900])
        ->and(Tax::on(4900, 0, false))->toBe(['tax' => 0, 'total' => 4900])
        ->and(Tax::on(0, 800, false))->toBe(['tax' => 0, 'total' => 0]);
});

it('charges tax to customers billed at home only', function () {
    config(['billing.tax.rate' => '8']);

    [, $team] = BillingWorld::owner();
    $customer = BillingCustomer::for($team);
    $tax = app(Tax::class);

    // Country unknown: the currency decides.
    expect($tax->rateFor($customer, 'MYR'))->toBe(800)
        ->and($tax->rateFor($customer, 'USD'))->toBe(0);

    $customer->forceFill(['country' => 'MY'])->save();
    expect($tax->rateFor($customer, 'USD'))->toBe(800);

    $customer->forceFill(['country' => 'SG'])->save();
    expect($tax->rateFor($customer, 'MYR'))->toBe(0);

    config(['billing.tax.rate' => 0]);
    expect($tax->rateFor($customer->forceFill(['country' => 'MY']), 'MYR'))->toBe(0);
});

it('prices an invoice: subtotal, discount, then tax', function () {
    $coupon = new Coupon(['code' => 'TEN', 'name' => 'Ten', 'percent_off' => '10.00', 'duration' => 'once']);

    $quote = Quote::make('MYR', [['description' => 'Pro plan, monthly', 'amount_minor' => 4900]], $coupon, 800);

    expect($quote->subtotal)->toBe(4900)
        ->and($quote->discount)->toBe(490)
        // 8% of 44.10 is 3.528, so 3.53.
        ->and($quote->tax)->toBe(353)
        ->and($quote->total)->toBe(4763);
});

it('never discounts below zero', function () {
    $coupon = new Coupon(['code' => 'BIG', 'name' => 'Big', 'amount_off_minor' => 10000, 'currency' => 'MYR', 'duration' => 'once']);

    $quote = Quote::make('MYR', [['description' => 'Pro', 'amount_minor' => 4900]], $coupon, 800);

    expect($quote->discount)->toBe(4900)->and($quote->tax)->toBe(0)->and($quote->total)->toBe(0);
});

it('prorates an upgrade halfway through a month', function () {
    [$start, $end] = period('2026-06-01 00:00:00', '2026-07-01 00:00:00');

    // 30 days, 15 left: half of each price.
    $proration = Proration::between(4900, 9900, $start, $end, CarbonImmutable::parse('2026-06-16 00:00:00'));

    expect($proration->credit)->toBe(2450)
        ->and($proration->charge)->toBe(4950)
        ->and($proration->due())->toBe(2500)
        ->and($proration->restartsPeriod)->toBeFalse();
});

it('prorates to the second', function () {
    [$start, $end] = period('2026-06-01 00:00:00', '2026-07-01 00:00:00');

    // 10 days and 6 hours gone of 30 days: 1,706,400 of 2,592,000 seconds are left.
    $proration = Proration::between(4900, 9900, $start, $end, CarbonImmutable::parse('2026-06-11 06:00:00'));

    expect($proration->remaining)->toBe(1706400)
        ->and($proration->total)->toBe(2592000)
        // 4900 x 0.658333 = 3225.83; 9900 x 0.658333 = 6517.5 (half goes up).
        ->and($proration->credit)->toBe(3226)
        ->and($proration->charge)->toBe(6518)
        ->and($proration->due())->toBe(3292);
});

it('charges nothing extra at the very end of a period and everything at its start', function () {
    [$start, $end] = period('2026-06-01 00:00:00', '2026-07-01 00:00:00');

    $atEnd = Proration::between(4900, 9900, $start, $end, $end);
    $atStart = Proration::between(4900, 9900, $start, $end, $start);
    $after = Proration::between(4900, 9900, $start, $end, $end->addDay());

    expect($atEnd->due())->toBe(0)
        ->and($atStart->due())->toBe(5000)
        ->and($after->due())->toBe(0);
});

it('starts a new period when the interval changes', function () {
    [$start, $end] = period('2026-06-01 00:00:00', '2026-07-01 00:00:00');

    // Monthly RM 49 to yearly RM 490, with 10 of 30 days used.
    $proration = Proration::between(4900, 49000, $start, $end, CarbonImmutable::parse('2026-06-11 00:00:00'), sameInterval: false);

    expect($proration->credit)->toBe(3267)
        ->and($proration->charge)->toBe(49000)
        ->and($proration->due())->toBe(45733)
        ->and($proration->restartsPeriod)->toBeTrue();
});

describe('a plan change', function () {
    beforeEach(function () {
        $this->travelTo(CarbonImmutable::parse('2026-06-16 00:00:00'));

        $this->plans = BillingWorld::plans();
        [, $this->team] = BillingWorld::owner();

        $this->subscribe = function (string $price, array $attributes = []): Subscription {
            $this->team->subscriptions()->live()->get()->each->update(['status' => SubscriptionStatus::Canceled, 'ended_at' => now()]);

            return $this->team->subscriptions()->create([
                'plan_id' => $this->plans['prices'][$price]->plan_id,
                'plan_price_id' => $this->plans['prices'][$price]->id,
                'gateway' => 'chip',
                'status' => SubscriptionStatus::Active,
                'current_period_start' => CarbonImmutable::parse('2026-06-01 00:00:00'),
                'current_period_end' => CarbonImmutable::parse('2026-07-01 00:00:00'),
                ...$attributes,
            ]);
        };
    });

    it('to a higher tier is an upgrade, charged now', function () {
        $change = app(Subscriptions::class)->previewChange(($this->subscribe)('pro.MYR.month'), $this->plans['prices']['team.MYR.month']);

        expect($change->kind)->toBe(PlanChange::UPGRADE)
            ->and($change->quote->subtotal)->toBe(2500)
            ->and($change->quote->total)->toBe(2500)
            ->and($change->quote->lines)->toHaveCount(2)
            ->and($change->effectiveAt->equalTo(now()))->toBeTrue();
    });

    it('adds tax to the difference', function () {
        config(['billing.tax.rate' => '8']);

        $change = app(Subscriptions::class)->previewChange(($this->subscribe)('pro.MYR.month'), $this->plans['prices']['team.MYR.month']);

        expect($change->quote->tax)->toBe(200)->and($change->quote->total)->toBe(2700);
    });

    it('discounts the difference by a percentage coupon that is still running', function () {
        $coupon = Coupon::query()->create(['code' => 'HALF', 'name' => 'Half', 'percent_off' => '50.00', 'duration' => 'forever']);

        $change = app(Subscriptions::class)->previewChange(($this->subscribe)('pro.MYR.month', ['coupon_id' => $coupon->id]), $this->plans['prices']['team.MYR.month']);

        expect($change->quote->discount)->toBe(1250)->and($change->quote->total)->toBe(1250);
    });

    it('leaves a fixed-amount coupon out of the difference', function () {
        $coupon = Coupon::query()->create(['code' => 'TENOFF', 'name' => 'Ten off', 'amount_off_minor' => 1000, 'currency' => 'MYR', 'duration' => 'forever']);

        $change = app(Subscriptions::class)->previewChange(($this->subscribe)('pro.MYR.month', ['coupon_id' => $coupon->id]), $this->plans['prices']['team.MYR.month']);

        expect($change->quote->discount)->toBe(0)->and($change->quote->total)->toBe(2500);
    });

    it('to a lower tier is a downgrade at the end of the period', function () {
        $subscription = ($this->subscribe)('team.MYR.month');
        $change = app(Subscriptions::class)->previewChange($subscription, $this->plans['prices']['pro.MYR.month']);

        expect($change->kind)->toBe(PlanChange::DOWNGRADE)
            ->and($change->quote)->toBeNull()
            ->and($change->effectiveAt->equalTo($subscription->current_period_end))->toBeTrue();
    });

    it('from monthly to yearly on the same plan is an upgrade with a new period', function () {
        $change = app(Subscriptions::class)->previewChange(($this->subscribe)('pro.MYR.month'), $this->plans['prices']['pro.MYR.year']);

        // Half a month of RM 49 is given back against a full year.
        expect($change->kind)->toBe(PlanChange::UPGRADE)
            ->and($change->proration->restartsPeriod)->toBeTrue()
            ->and($change->quote->total)->toBe(49000 - 2450);
    });

    it('from yearly to monthly waits for the year to end', function () {
        $subscription = ($this->subscribe)('pro.MYR.year', ['current_period_end' => CarbonImmutable::parse('2027-06-01 00:00:00')]);

        expect(app(Subscriptions::class)->previewChange($subscription, $this->plans['prices']['pro.MYR.month'])->kind)->toBe(PlanChange::DOWNGRADE);
    });

    it('waits for the period end when the unused time is worth more than the new plan', function () {
        // A year of Pro, barely used, against one month of Team.
        $subscription = ($this->subscribe)('pro.MYR.year', ['current_period_end' => CarbonImmutable::parse('2027-06-01 00:00:00')]);

        expect(app(Subscriptions::class)->previewChange($subscription, $this->plans['prices']['team.MYR.month'])->kind)->toBe(PlanChange::DOWNGRADE);
    });

    it('cannot change currency', function () {
        app(Subscriptions::class)->previewChange(($this->subscribe)('pro.MYR.month'), $this->plans['prices']['team.USD.month']);
    })->throws(BillingException::class);
});
