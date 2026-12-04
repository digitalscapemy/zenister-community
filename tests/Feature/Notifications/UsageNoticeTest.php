<?php

use App\Entitlements\Entitlements;
use App\Entitlements\Limit;
use App\Enums\TeamRole;
use App\Exceptions\PlanLimitReached;
use App\Models\User;
use App\Notifications\Billing\UsageNearLimitNotification;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Channels\ConnectsChannels;

uses(ConnectsChannels::class);

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2026-11-18 02:00:00', 'UTC'));

    [$this->owner, $this->team] = $this->workspace();

    $this->admin = User::factory()->create();
    $this->editor = User::factory()->create();
    $this->team->members()->attach($this->admin, ['role' => TeamRole::Admin->value]);
    $this->team->members()->attach($this->editor, ['role' => TeamRole::Editor->value]);

    $this->planFor($this->team, [Limit::PostsMonthly->value => 10, Limit::ApiCallsMonthly->value => null]);

    $this->usage = fn () => app(Entitlements::class)->for($this->team);
    $this->notices = fn (User $user) => $user->notifications()->where('type', UsageNearLimitNotification::class)->get();
    $this->claimed = fn () => DB::table('usage_counters')->where('team_id', $this->team->id)->whereNotNull('notified_80_at')->count();
});

it('says nothing below 80% of a limit', function () {
    ($this->usage)()->reserve(Limit::PostsMonthly, 7);

    expect(($this->notices)($this->owner))->toHaveCount(0)
        ->and(($this->claimed)())->toBe(0);
});

it('tells the owner and the admins once when 80% of a monthly limit is used', function () {
    ($this->usage)()->reserve(Limit::PostsMonthly, 7);
    ($this->usage)()->reserve(Limit::PostsMonthly, 1);

    $row = ($this->notices)($this->owner)->sole();

    expect($row->data)->toMatchArray([
        'kind' => 'usage_limit_near',
        'title' => "{$this->team->name} has used 80% of its posts per month",
        'team_id' => $this->team->id,
        'limit' => 'posts_per_month',
        'used' => 8,
        'allowed' => 10,
    ])
        ->and($row->data['url'])->toEndWith("/settings/workspaces/{$this->team->slug}/billing")
        ->and(($this->notices)($this->admin))->toHaveCount(1)
        ->and(($this->notices)($this->editor))->toHaveCount(0)
        ->and(($this->claimed)())->toBe(1);

    // More usage in the same month, up to and past the limit: not said again.
    ($this->usage)()->reserve(Limit::PostsMonthly, 1);
    ($this->usage)()->reserve(Limit::PostsMonthly, 1);

    expect(fn () => ($this->usage)()->reserve(Limit::PostsMonthly, 1))->toThrow(PlanLimitReached::class);

    // Given back and used again: still the same month, still said once.
    ($this->usage)()->release(Limit::PostsMonthly, 5);
    ($this->usage)()->reserve(Limit::PostsMonthly, 4);

    expect(($this->notices)($this->owner))->toHaveCount(1)
        ->and(($this->notices)($this->admin))->toHaveCount(1);
});

it('says it again in the next period', function () {
    ($this->usage)()->reserve(Limit::PostsMonthly, 9);

    expect(($this->notices)($this->owner))->toHaveCount(1);

    $this->travelTo(CarbonImmutable::parse('2026-12-03 02:00:00', 'UTC'));

    ($this->usage)()->reserve(Limit::PostsMonthly, 5);
    expect(($this->notices)($this->owner))->toHaveCount(1);

    ($this->usage)()->reserve(Limit::PostsMonthly, 3);

    expect(($this->notices)($this->owner))->toHaveCount(2)
        ->and(($this->claimed)())->toBe(2);
});

it('counts each month a post is scheduled in on its own', function () {
    $january = CarbonImmutable::parse('2027-01-15 09:00:00', 'UTC');

    ($this->usage)()->reserve(Limit::PostsMonthly, 8, $january);
    ($this->usage)()->reserve(Limit::PostsMonthly, 2);

    $row = ($this->notices)($this->owner)->sole();

    // About January, not about the month it was scheduled from.
    expect($row->data['used'])->toBe(8)
        ->and($row->data['resets_on'])->toBe('2027-02-01');
});

it('says nothing for a limit that is unlimited', function () {
    ($this->usage)()->reserve(Limit::ApiCallsMonthly, 100000);

    expect(($this->notices)($this->owner))->toHaveCount(0)
        ->and(($this->claimed)())->toBe(0);
});

it('takes the notice back with the transaction that used the limit', function () {
    try {
        DB::transaction(function () {
            ($this->usage)()->reserve(Limit::PostsMonthly, 9);

            throw new RuntimeException('The post could not be scheduled after all.');
        });
    } catch (RuntimeException) {
        // Rolled back.
    }

    expect(($this->notices)($this->owner))->toHaveCount(0)
        ->and(($this->claimed)())->toBe(0)
        ->and(($this->usage)()->used(Limit::PostsMonthly))->toBe(0);

    // The next one that stays is the one that is announced.
    DB::transaction(fn () => ($this->usage)()->reserve(Limit::PostsMonthly, 9));

    expect(($this->notices)($this->owner))->toHaveCount(1);
});

it('respects who switched the notice off', function () {
    $this->actingAs($this->admin)->put('/settings/notifications', ['preferences' => ['usage_limit_near' => ['in_app' => false]]])->assertSessionHasNoErrors();

    ($this->usage)()->reserve(Limit::PostsMonthly, 8);

    expect(($this->notices)($this->owner))->toHaveCount(1)
        ->and(($this->notices)($this->admin))->toHaveCount(0);
});
