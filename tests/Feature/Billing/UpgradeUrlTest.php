<?php

use App\Billing\UpgradeUrl;
use App\Entitlements\Entitlements;
use App\Entitlements\Feature;
use App\Entitlements\Limit;
use App\Exceptions\ConnectorNotInPlan;
use App\Exceptions\FeatureNotInPlan;
use App\Exceptions\PlanLimitReached;
use App\Http\Middleware\EnsureTeamMembership;
use App\Models\Team;
use App\Models\User;
use Illuminate\Support\Facades\Route;

/*
| Every 402 says where the plan can be changed: the Plan and billing screen
| of the workspace, at the plan picker.
*/

beforeEach(function () {
    $this->user = User::factory()->create();
    $this->team = $this->user->currentTeam;
    $this->url = url("/settings/workspaces/{$this->team->slug}/billing").'#plans';
});

it('is the billing screen of the workspace, at the plans', function () {
    expect(UpgradeUrl::for($this->team))->toBe($this->url);
});

it('knows no workspace outside a request about one', function () {
    expect(UpgradeUrl::current())->toBeNull();
});

it('is carried by a limit the entitlements service refuses', function () {
    // No plan meters API calls any more (2026-11-25), so an admin override does.
    $this->team->forceFill(['limit_overrides' => [Limit::ApiCallsMonthly->value => ['value' => 0]]])->save();
    app(Entitlements::class)->flush();

    $entitlements = app(Entitlements::class)->for($this->team);

    try {
        // The free plan allows one member, and the owner is that one.
        $entitlements->ensure(Limit::Members);
        $this->fail('The limit was not enforced.');
    } catch (PlanLimitReached $e) {
        expect($e->upgradeUrl())->toBe($this->url)
            ->and($e->toArray()['upgrade_url'])->toBe($this->url);
    }

    try {
        $entitlements->ensureFeature(Feature::Insights);
        $this->fail('The feature was not refused.');
    } catch (FeatureNotInPlan $e) {
        expect($e->upgradeUrl())->toBe($this->url);
    }

    try {
        // The override allows no API calls at all.
        $entitlements->reserve(Limit::ApiCallsMonthly);
        $this->fail('The metered limit was not enforced.');
    } catch (PlanLimitReached $e) {
        expect($e->upgradeUrl())->toBe($this->url);
    }
});

it('points at the workspace it was thrown for, not the one in the request', function () {
    $other = Team::factory()->create();

    Route::post('_test/upgrade/other', fn () => throw (new PlanLimitReached(Limit::Channels, 3, 3))->forTeam($other))->middleware('web');

    $this->actingAs($this->user)->postJson('_test/upgrade/other')
        ->assertStatus(402)
        ->assertJsonPath('upgrade_url', url("/settings/workspaces/{$other->slug}/billing").'#plans');
});

it('answers JSON with the upgrade URL of the workspace in the path', function (Closure $exception, string $code) {
    Route::post('{current_team}/_test/upgrade', fn () => throw $exception())
        ->middleware(['web', 'auth', EnsureTeamMembership::class]);

    $this->actingAs($this->user)->postJson("/{$this->team->slug}/_test/upgrade")
        ->assertStatus(402)
        ->assertHeader('Content-Type', 'application/problem+json')
        ->assertJsonPath('code', $code)
        ->assertJsonPath('upgrade_url', $this->url);
})->with([
    'a limit' => [fn () => new PlanLimitReached(Limit::MediaStorage, 10, 10), 'plan_limit_reached'],
    'a feature' => [fn () => new FeatureNotInPlan(Feature::Insights), 'feature_not_in_plan'],
    'a connector' => [fn () => new ConnectorNotInPlan('x', 'X'), 'connector_not_in_plan'],
]);

it('falls back to the workspace the signed-in person is working in', function () {
    Route::post('_test/upgrade/current', fn () => throw new FeatureNotInPlan(Feature::Api))->middleware('web');

    $this->actingAs($this->user)->postJson('_test/upgrade/current')
        ->assertStatus(402)
        ->assertJsonPath('upgrade_url', $this->url);

    // Nobody signed in, no workspace in the path: nothing to link to.
    auth()->logout();

    $this->postJson('_test/upgrade/current')->assertStatus(402)->assertJsonPath('upgrade_url', null);
});

it('sends an Inertia form back with a toast that links to the plans', function () {
    Route::post('{current_team}/_test/upgrade', fn () => throw new PlanLimitReached(Limit::Channels, 3, 3))
        ->middleware(['web', 'auth', EnsureTeamMembership::class]);

    $this->actingAs($this->user)
        ->from('/app/channels')
        ->post("/{$this->team->slug}/_test/upgrade", [], ['X-Inertia' => 'true'])
        ->assertRedirect('/app/channels')
        ->assertSessionHasErrors(['entitlement' => "Your plan's limit for channels has been reached."])
        ->assertInertiaFlash('toast', [
            'type' => 'error',
            'message' => "Your plan's limit for channels has been reached.",
            'action' => ['label' => 'See plans', 'url' => $this->url],
        ]);
});
