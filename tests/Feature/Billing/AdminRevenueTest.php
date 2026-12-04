<?php

use App\Billing\RevenueReport;
use App\Entitlements\Entitlements;
use App\Entitlements\Limit;
use App\Enums\PaymentStatus;
use App\Enums\SubscriptionStatus;
use App\Filament\Resources\Teams\Pages\ViewTeam;
use App\Filament\Resources\WorkspaceUsage\Pages\ListWorkspaceUsage;
use App\Filament\Resources\WorkspaceUsage\WorkspaceUsageResource;
use App\Filament\Widgets\RevenueStats;
use App\Models\Payment;
use App\Models\Subscription;
use App\Models\Team;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use Tests\Feature\Billing\BillingWorld;

/*
| /admin: the revenue numbers on the dashboard, and usage per workspace.
*/

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2026-06-15 09:00:00'));

    BillingWorld::boot();

    $this->plans = BillingWorld::plans();
    $this->admin = superadmin();

    // A workspace on a price at a gateway, as checkout leaves it.
    $this->paying = function (string $key, string $gateway = 'chip', array $attributes = []): Subscription {
        [, $team] = BillingWorld::owner();
        $price = $this->plans['prices'][$key];

        return tap($team->subscriptions()->live()->firstOrFail())->update([
            'plan_id' => $price->plan_id,
            'plan_price_id' => $price->id,
            'gateway' => $gateway,
            'status' => SubscriptionStatus::Active,
            'current_period_start' => now(),
            'current_period_end' => now()->addMonthNoOverflow(),
            ...$attributes,
        ]);
    };

    $this->report = fn (): array => app(RevenueReport::class)->summary();
});

it('starts at nothing', function () {
    expect(($this->report)())->toMatchArray([
        'month' => 'June 2026', 'mrr' => [], 'paying' => 0, 'by_plan' => [], 'trials' => 0,
        'canceling' => 0, 'churned' => 0, 'churn_rate' => null, 'failed_payments' => 0, 'past_due' => 0,
    ]);
});

it('adds up monthly recurring revenue per currency, a year counted as a twelfth', function () {
    ($this->paying)('pro.MYR.month');            // RM 49
    ($this->paying)('pro.MYR.month');            // RM 49
    ($this->paying)('team.MYR.year');            // RM 990 a year: RM 82.50 a month
    ($this->paying)('pro.USD.month', 'stripe');  // $12
    ($this->paying)('team.USD.year', 'stripe');  // $240 a year: $20 a month

    // Not paying: a plan given by hand, a trial, a subscription that ended.
    [, $comped] = BillingWorld::owner();
    $comped->subscriptions()->live()->firstOrFail()->update(['plan_id' => $this->plans['team']->id, 'plan_price_id' => $this->plans['prices']['team.MYR.month']->id]);

    [, $trying] = BillingWorld::owner();
    $trying->subscriptions()->live()->firstOrFail()->update([
        'plan_id' => $this->plans['pro']->id, 'plan_price_id' => $this->plans['prices']['pro.MYR.month']->id,
        'status' => SubscriptionStatus::Trialing, 'trial_ends_at' => now()->addDays(10),
    ]);

    ($this->paying)('pro.MYR.month', 'chip', ['status' => SubscriptionStatus::Canceled, 'ended_at' => now()->subMonths(2)]);

    $report = ($this->report)();

    expect($report['mrr'])->toBe(['MYR' => 4900 + 4900 + 8250, 'USD' => 1200 + 2000])
        ->and($report['paying'])->toBe(5)
        ->and($report['by_plan'])->toBe([['plan' => 'Team', 'count' => 2], ['plan' => 'Pro', 'count' => 3]])
        ->and($report['trials'])->toBe(1);
});

it('counts a past-due plan as revenue and as a problem', function () {
    ($this->paying)('pro.MYR.month', 'chip', ['status' => SubscriptionStatus::PastDue]);
    ($this->paying)('pro.MYR.month', 'chip', ['cancel_at_period_end' => true]);

    $report = ($this->report)();

    expect($report['mrr'])->toBe(['MYR' => 9800])
        ->and($report['past_due'])->toBe(1)
        ->and($report['canceling'])->toBe(1);
});

it('counts the workspaces that stopped paying this month', function () {
    // Four were paying when June began.
    $this->travelTo(CarbonImmutable::parse('2026-05-10 09:00:00'));

    $stays = ($this->paying)('pro.MYR.month');
    $leaves = ($this->paying)('pro.MYR.month');
    $expires = ($this->paying)('team.MYR.month');
    $switches = ($this->paying)('pro.MYR.month');
    $leftInMay = ($this->paying)('pro.MYR.month');

    $leftInMay->update(['status' => SubscriptionStatus::Canceled, 'ended_at' => now()->addDays(5)]);

    $this->travelTo(CarbonImmutable::parse('2026-06-15 09:00:00'));

    $leaves->update(['status' => SubscriptionStatus::Canceled, 'ended_at' => now()->subDays(3)]);
    $expires->update(['status' => SubscriptionStatus::Expired, 'ended_at' => now()->subDay()]);

    // Ended and replaced by another paid subscription: not a loss.
    $switches->update(['status' => SubscriptionStatus::Canceled, 'ended_at' => now()->subDay()]);
    Subscription::factory()->create([
        'team_id' => $switches->team_id, 'plan_id' => $this->plans['pro']->id, 'plan_price_id' => $this->plans['prices']['pro.USD.month']->id,
        'gateway' => 'stripe', 'current_period_end' => now()->addMonth(),
    ]);

    // A free plan that ended is nobody leaving.
    [, $free] = BillingWorld::owner();
    $free->subscriptions()->live()->firstOrFail()->update(['status' => SubscriptionStatus::Canceled, 'ended_at' => now()]);

    $report = ($this->report)();

    expect($report['churned'])->toBe(2)
        ->and($report['churn_rate'])->toBe('50')
        ->and($report['paying'])->toBe(2)
        ->and($stays->fresh()->status)->toBe(SubscriptionStatus::Active);
});

it('counts the payments that failed this month', function () {
    $subscription = ($this->paying)('pro.MYR.month');

    $payment = fn (PaymentStatus $status, string $id, ?CarbonImmutable $at = null) => Payment::query()->forceCreate([
        'team_id' => $subscription->team_id, 'gateway' => 'chip', 'gateway_payment_id' => $id, 'status' => $status,
        'amount_minor' => 4900, 'currency' => 'MYR', 'created_at' => $at ?? now(), 'updated_at' => $at ?? now(),
    ]);

    $payment(PaymentStatus::Failed, 'pur_1');
    $payment(PaymentStatus::Failed, 'pur_2', CarbonImmutable::parse('2026-06-01 00:00:00'));
    $payment(PaymentStatus::Failed, 'pur_3', CarbonImmutable::parse('2026-05-31 23:59:59'));
    $payment(PaymentStatus::Succeeded, 'pur_4');

    expect(($this->report)()['failed_payments'])->toBe(2);
});

it('shows the numbers on the admin dashboard', function () {
    ($this->paying)('pro.MYR.month');
    ($this->paying)('team.MYR.year');
    ($this->paying)('pro.USD.month', 'stripe', ['status' => SubscriptionStatus::PastDue]);

    $this->actingAs($this->admin)->get('/admin')->assertOk()->assertSeeLivewire(RevenueStats::class);

    Livewire::actingAs($this->admin)->test(RevenueStats::class)
        ->assertSee('MRR (MYR)')
        ->assertSee('RM 131.50')
        ->assertSee('MRR (USD)')
        ->assertSee('$12.00')
        ->assertSee('Active subscriptions')
        ->assertSee('Team 1, Pro 2')
        ->assertSee('Trials')
        ->assertSee('Churn in June 2026')
        ->assertSee('Failed payments in June 2026')
        ->assertSee('1 workspace is past due now');
});

it('shows a zero in the first currency while nobody pays', function () {
    Livewire::actingAs($this->admin)->test(RevenueStats::class)
        ->assertSee('RM 0.00')
        ->assertSee('No paying workspace yet');
});

describe('usage per workspace', function () {
    beforeEach(function () {
        [$this->owner, $this->team] = BillingWorld::owner();
    });

    it('is for superadmins', function () {
        $this->actingAs($this->owner)->get('/admin/usage')->assertForbidden();
        $this->actingAs($this->admin)->get('/admin/usage')->assertOk();
    });

    it('lists every counter against the limit that applies', function () {
        // No plan meters posts or API calls any more (2026-11-25), so overrides do:
        // 24 of 30 posts this month, no API calls, and unlimited channels.
        DB::table('usage_counters')->insert([
            'team_id' => $this->team->id, 'metric' => Limit::PostsMonthly->value,
            'period_start' => '2026-06-01', 'used' => 24, 'updated_at' => now(),
        ]);

        $this->team->forceFill(['limit_overrides' => [
            Limit::Channels->value => ['value' => null],
            Limit::PostsMonthly->value => ['value' => 30],
            Limit::ApiCallsMonthly->value => ['value' => 0],
        ]])->save();
        app(Entitlements::class)->flush();

        expect(WorkspaceUsageResource::describe($this->team, Limit::PostsMonthly))->toBe('24 of 30')
            ->and(WorkspaceUsageResource::share($this->team, Limit::PostsMonthly))->toBe('80%')
            ->and(WorkspaceUsageResource::color($this->team, Limit::PostsMonthly))->toBe('warning')
            // The owner is the one member the free plan allows.
            ->and(WorkspaceUsageResource::describe($this->team, Limit::Members))->toBe('1 of 1')
            ->and(WorkspaceUsageResource::share($this->team, Limit::Members))->toBe('Limit reached')
            ->and(WorkspaceUsageResource::color($this->team, Limit::Members))->toBe('danger')
            ->and(WorkspaceUsageResource::describe($this->team, Limit::Channels))->toBe('0 of unlimited')
            ->and(WorkspaceUsageResource::share($this->team, Limit::Channels))->toBeNull()
            ->and(WorkspaceUsageResource::describe($this->team, Limit::MediaStorage))->toBe('0 of 1 GB')
            ->and(WorkspaceUsageResource::share($this->team, Limit::MediaStorage))->toBe('0%')
            ->and(WorkspaceUsageResource::color($this->team, Limit::MediaStorage))->toBeNull()
            // The override allows none at all.
            ->and(WorkspaceUsageResource::describe($this->team, Limit::ApiCallsMonthly))->toBe('0 of 0')
            ->and(WorkspaceUsageResource::share($this->team, Limit::ApiCallsMonthly))->toBe('Not in plan')
            ->and(WorkspaceUsageResource::resetsOn())->toBe('1 July 2026');

        Livewire::actingAs($this->admin)->test(ListWorkspaceUsage::class)
            ->assertCanSeeTableRecords([$this->team])
            ->assertSee('24 of 30')
            ->assertSee('80%')
            ->assertSee('Limit reached')
            ->assertSee('0 of unlimited')
            ->assertSee('Not in plan')
            ->assertSee('1 July 2026');
    });

    it('can be narrowed to one plan', function () {
        $pro = ($this->paying)('pro.MYR.month');

        Livewire::actingAs($this->admin)->test(ListWorkspaceUsage::class)
            ->filterTable('plan', $this->plans['pro']->id)
            ->assertCanSeeTableRecords([Team::query()->findOrFail($pro->team_id)])
            ->assertCanNotSeeTableRecords([$this->team]);
    });

    it('shows the same counters on the page of one workspace', function () {
        DB::table('usage_counters')->insert([
            'team_id' => $this->team->id, 'metric' => Limit::PostsMonthly->value,
            'period_start' => '2026-06-01', 'used' => 30, 'updated_at' => now(),
        ]);

        $this->team->forceFill(['limit_overrides' => [Limit::PostsMonthly->value => ['value' => 30]]])->save();
        app(Entitlements::class)->flush();

        Livewire::actingAs($this->admin)->test(ViewTeam::class, ['record' => $this->team->getRouteKey()])
            ->assertSee('30 of 30')
            ->assertSee('Limit reached')
            ->assertSee('1 July 2026');
    });
});
