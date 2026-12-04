<?php

use App\Entitlements\Entitlements;
use App\Entitlements\Feature;
use App\Entitlements\Limit;
use App\Enums\TeamPermission;
use App\Enums\TeamRole;
use App\Filament\Resources\Plans\PlanResource;
use App\Models\Team;
use App\Models\User;
use App\Support\Cloud;

/*
| SELF_HOSTED=true: a copy without the private cloud/ folder. No plan limits,
| no billing screens. (phpunit.xml runs the rest of the suite with it off.)
*/

beforeEach(function () {
    config(['zenister.self_hosted' => true]);
});

it('reads the edition from config', function () {
    expect(Cloud::selfHosted())->toBeTrue()
        ->and(Cloud::billingEnabled())->toBeFalse();

    config(['zenister.self_hosted' => false]);

    expect(Cloud::selfHosted())->toBeFalse()
        ->and(Cloud::billingEnabled())->toBeTrue();
});

it('lifts every plan limit and turns every feature on', function () {
    $entitlements = app(Entitlements::class)->for(Team::factory()->create());

    foreach (Limit::cases() as $limit) {
        expect($entitlements->limit($limit))->toBeNull();
    }

    foreach (Feature::cases() as $feature) {
        expect($entitlements->allows($feature))->toBeTrue();
    }

    expect($entitlements->allowsConnector('instagram'))->toBeTrue()
        ->and($entitlements->excludesConnector('tiktok'))->toBeFalse();

    // Never throws, however much is asked for.
    $entitlements->ensure(Limit::Channels, 10_000);
});

it('still applies a limit an admin set on the workspace', function () {
    $team = Team::factory()->create([
        'limit_overrides' => [Limit::Channels->value => ['value' => 2]],
    ]);

    expect(app(Entitlements::class)->for($team)->limit(Limit::Channels))->toBe(2);
});

it('lets anyone make more workspaces', function () {
    expect(User::factory()->create()->canCreateWorkspaces())->toBeTrue();
});

it('takes billing away from every role', function () {
    foreach (TeamRole::cases() as $role) {
        expect($role->hasPermission(TeamPermission::ViewBilling))->toBeFalse()
            ->and($role->hasPermission(TeamPermission::ManageBilling))->toBeFalse();
    }

    // Everything else the owner had is still there.
    expect(TeamRole::Owner->hasPermission(TeamPermission::UpdateTeam))->toBeTrue();

    config(['zenister.self_hosted' => false]);

    expect(TeamRole::Owner->hasPermission(TeamPermission::ManageBilling))->toBeTrue();
});

it('hides the billing resources in /admin', function () {
    $this->actingAs(superadmin());

    expect(PlanResource::getAuthorizationResponse('viewAny')->allowed())->toBeFalse();

    config(['zenister.self_hosted' => false]);

    expect(PlanResource::getAuthorizationResponse('viewAny')->allowed())->toBeTrue();
});

it('starts at the app and has no marketing site without cloud/', function () {
    if (Cloud::installed()) {
        $this->markTestSkipped('The cloud edition is installed: it serves the site.');
    }

    $this->get('/')->assertRedirect(route('plan'));
    $this->get('/pricing')->assertNotFound();
    $this->get('/privacy')->assertNotFound();

    config(['zenister.legal.privacy_url' => 'https://example.com/privacy']);
    $this->get('/privacy')->assertRedirect('https://example.com/privacy');
});
