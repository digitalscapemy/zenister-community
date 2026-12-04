<?php

use App\Entitlements\Entitlements;
use App\Entitlements\Feature;
use App\Entitlements\Limit;
use App\Entitlements\TeamEntitlements;
use App\Enums\TeamRole;
use App\Insights\DateRange;
use App\Insights\HistoryLimitExceeded;
use App\Insights\InsightsHistory;
use App\Insights\InsightsReport;
use App\Models\Plan;
use Carbon\CarbonImmutable;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Feature\Insights\SeedsInsights;

uses(SeedsInsights::class);

beforeEach(function () {
    $this->withoutVite();

    [$this->user, $this->team] = $this->workspace(TeamRole::Editor);
    $this->team->forceFill(['timezone' => 'Asia/Kuala_Lumpur'])->save();
    $this->actingAs($this->user);

    // Noon on Tuesday 24 November in Kuala Lumpur.
    $this->travelTo(CarbonImmutable::parse('2026-11-24 04:00:00', 'UTC'));
    $this->zone = 'Asia/Kuala_Lumpur';
    $this->history = app(InsightsHistory::class);
});

/** Take the limit out of every plan that is already there, so a test decides what exists. */
function forgetHistoryLimits(): void
{
    foreach (Plan::query()->get() as $plan) {
        $entitlements = $plan->entitlements;
        unset($entitlements[Limit::InsightsHistoryDays->value]);
        $plan->forceFill(['entitlements' => $entitlements])->save();
    }

    app(Entitlements::class)->flush();
    app(InsightsHistory::class)->flush();
}

it('is a plan limit like the others', function () {
    expect(Limit::InsightsHistoryDays->value)->toBe('insights.history_days')
        ->and(Limit::InsightsHistoryDays->apiName())->toBe('insights_history_days')
        ->and(Limit::InsightsHistoryDays->isMetered())->toBeFalse()
        ->and(Limit::InsightsHistoryDays->unitMultiplier())->toBe(1);

    $this->insightsPlan($this->team, true, 90);

    $plan = app(Entitlements::class)->for($this->team);

    // Nothing is "used": the limit is a window, not a count.
    expect($plan->limit(Limit::InsightsHistoryDays))->toBe(90)
        ->and($plan->used(Limit::InsightsHistoryDays))->toBe(0);

    // Never refuses anything by counting: only a range can be out of reach.
    $plan->ensure(Limit::InsightsHistoryDays, 50);
});

it('counts the days back from today in the workspace timezone', function () {
    $this->insightsPlan($this->team, true, 90);

    expect($this->history->days($this->team))->toBe(90)
        // Today and the 89 days before it: exactly "Last 90 days".
        ->and($this->history->earliest($this->team, $this->zone))->toBe('2026-08-27')
        ->and($this->history->allows($this->team, DateRange::resolve('90d', null, null, $this->zone)))->toBeTrue()
        ->and($this->history->allows($this->team, DateRange::resolve('custom', '2026-08-26', '2026-09-10', $this->zone)))->toBeFalse()
        // Los Angeles is still on the 23rd.
        ->and($this->history->earliest($this->team, 'America/Los_Angeles'))->toBe('2026-08-26')
        ->and($this->history->toArray($this->team, $this->zone))->toBe(['days' => 90, 'earliest' => '2026-08-27']);

    expect(fn () => $this->history->ensure($this->team, DateRange::resolve('custom', '2026-08-01', '2026-08-20', $this->zone)))
        ->toThrow(HistoryLimitExceeded::class, 'Your plan shows the last 90 days of insights, back to 2026-08-27. Upgrade the workspace\'s plan to look further back.');

    $this->history->ensure($this->team, DateRange::resolve('30d', null, null, $this->zone));
});

it('has no limit on an unlimited plan and a floor when nobody set a number', function () {
    $this->insightsPlan($this->team, true, null);

    expect($this->history->days($this->team))->toBeNull()
        ->and($this->history->earliest($this->team, $this->zone))->toBeNull()
        ->and($this->history->allows($this->team, DateRange::resolve('custom', '2025-12-01', '2026-01-31', $this->zone)))->toBeTrue();

    // Insights in the plan, no number anywhere: the default range still opens.
    $this->planFor($this->team, [Feature::Insights->value => true, TeamEntitlements::CONNECTORS => '*']);
    forgetHistoryLimits();

    expect($this->history->days($this->team))->toBe(30)
        ->and($this->history->allows($this->team, DateRange::resolve('30d', null, null, $this->zone)))->toBeTrue()
        ->and($this->history->allows($this->team, DateRange::resolve('90d', null, null, $this->zone)))->toBeFalse();

    // A workspace override wins over the plan.
    $this->team->forceFill(['limit_overrides' => [Limit::InsightsHistoryDays->value => ['value' => 365]]])->save();
    app(Entitlements::class)->flush();

    expect($this->history->days($this->team->fresh()))->toBe(365);
});

it('refuses a range before the plan\'s history on the screen, with the upgrade sentence', function () {
    $this->insightsPlan($this->team, true, 90);
    $channel = $this->insightsChannel($this->team, 'x', ['external_id' => '42']);
    $this->channelDay($channel, '2026-08-10', ['impressions' => 500]);
    $this->channelDay($channel, '2026-11-20', ['impressions' => 700]);
    $this->actingAs($this->user);

    $this->get('/app/insights?range=custom&from=2026-08-01&to=2026-08-20')
        ->assertOk()->assertInertia(fn (Assert $page) => $page
        ->component('insights')
        ->where('locked', false)
        ->where('history', ['days' => 90, 'earliest' => '2026-08-27'])
        ->where('refused.message', 'Your plan shows the last 90 days of insights, back to 2026-08-27. Upgrade the workspace\'s plan to look further back.')
        ->where('range.from', '2026-08-01')
        ->has('channels', 1)
        // Nothing of those days is read.
        ->missing('summary')
        ->missing('posts')
        ->missing('channel_rows'));

    $this->get('/app/insights?range=90d')
        ->assertOk()->assertInertia(fn (Assert $page) => $page
        ->where('refused', null)
        ->where('history.days', 90)
        ->where('summary.totals.impressions', 700));
});

it('refuses the export and the post detail the same way', function () {
    $this->insightsPlan($this->team, true, 90);
    $channel = $this->insightsChannel($this->team, 'x', ['external_id' => '42']);
    $old = $this->publishedTarget($channel, '1', '2026-08-10 03:00:00', 'Old post');
    $new = $this->publishedTarget($channel, '2', '2026-11-20 03:00:00', 'New post');
    $this->actingAs($this->user);

    foreach (['overview', 'channels', 'posts', 'followers'] as $report) {
        $response = $this->get("/app/insights/export.csv?report={$report}&range=custom&from=2026-08-01&to=2026-08-20");

        $response->assertStatus(402);
        expect($response->getContent())->toContain('Your plan shows the last 90 days of insights')->toContain('Upgrade');
    }

    $this->get('/app/insights/export.csv?report=posts&range=90d')->assertOk();

    // API style clients get the problem document.
    $this->getJson('/app/insights/export.csv?range=custom&from=2026-08-01&to=2026-08-20')
        ->assertStatus(402)
        ->assertJsonPath('code', 'plan_limit_reached')
        ->assertJsonPath('limit', 'insights_history_days')
        ->assertJsonPath('allowed', 90)
        ->assertJsonPath('earliest', '2026-08-27');

    $this->getJson("/app/insights/posts/{$old->id}")->assertStatus(402)->assertJsonPath('limit', 'insights_history_days');
    $this->get("/app/insights/export.csv?report=post&post={$old->id}")->assertStatus(402);
    $this->getJson("/app/insights/posts/{$new->id}")->assertOk()->assertJsonPath('post.id', $new->id);
});

it('keeps the longest history any plan or override allows, plus a margin', function () {
    forgetHistoryLimits();

    // Nobody set the limit: nothing may be deleted.
    expect($this->history->retentionDays())->toBeNull()
        ->and($this->history->keptSince())->toBeNull();

    Plan::factory()->withEntitlements([Limit::InsightsHistoryDays->value => 90])->create();
    Plan::factory()->withEntitlements([Limit::InsightsHistoryDays->value => 365])->create();
    $this->history->flush();

    expect($this->history->retentionDays())->toBe(395)
        // 395 days kept, cut in UTC: the 394 days before today are certainly there.
        ->and($this->history->keptSince())->toBe('2025-10-26');

    // An override longer than every plan counts; an expired one does not.
    $this->team->forceFill(['limit_overrides' => [Limit::InsightsHistoryDays->value => ['value' => 500]]])->save();
    expect($this->history->retentionDays())->toBe(530);

    $this->team->forceFill(['limit_overrides' => [Limit::InsightsHistoryDays->value => ['value' => 500, 'expires_at' => '2026-01-01T00:00:00Z']]])->save();
    expect($this->history->retentionDays())->toBe(395);

    // One unlimited plan: everything is kept.
    Plan::factory()->withEntitlements([Limit::InsightsHistoryDays->value => null])->create();
    expect($this->history->retentionDays())->toBeNull();
});

it('does not compare with a period that is no longer stored in full', function () {
    forgetHistoryLimits();
    $this->insightsPlan($this->team, true, 365);

    $channel = $this->insightsChannel($this->team, 'x', ['external_id' => '42']);

    $this->channelDay($channel, '2026-11-20', ['impressions' => 300, 'followers' => 1000]);
    $this->channelDay($channel, '2026-10-20', ['impressions' => 200, 'followers' => 900]);
    // 400 days back: older than the 395 days that are kept, so it may be half deleted.
    $this->channelDay($channel, '2025-10-25', ['impressions' => 999]);

    $report = app(InsightsReport::class);

    $month = $report->summary($this->team, DateRange::resolve('30d', null, null, $this->zone));

    expect($month['comparable'])->toBeTrue()
        ->and($month['previous']['impressions'])->toBe(200)
        ->and($month['follower_change'])->toBe(100);

    // 300 days: the period before starts 600 days back.
    $long = $report->summary($this->team, DateRange::resolve('custom', '2026-01-29', '2026-11-24', $this->zone));

    expect($long['comparable'])->toBeFalse()
        ->and($long['totals']['impressions'])->toBe(500)
        ->and($long['previous']['impressions'])->toBeNull();

    expect($report->channelRows($this->team, DateRange::resolve('custom', '2026-01-29', '2026-11-24', $this->zone))[0]['previous']['impressions'])->toBeNull();

    // Unlimited: nothing is ever deleted, so every period compares.
    $this->insightsPlan($this->team, true, null);

    $unlimited = app(InsightsReport::class)->summary($this->team, DateRange::resolve('custom', '2026-01-29', '2026-11-24', $this->zone));

    expect($unlimited['comparable'])->toBeTrue()->and($unlimited['previous']['impressions'])->toBe(999);
});
