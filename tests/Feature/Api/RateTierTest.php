<?php

use App\Api\RateTier;
use Illuminate\Support\Facades\Cache;
use Tests\Feature\Api\Support\UsesApi;

uses(UsesApi::class);

/*
| Requests a minute by connected channels: 60, 600 or 1,200
| (docs/API.md 1.9).
*/

it('picks the tier by how many channels are connected', function (int $channels, int $perMinute) {
    expect(RateTier::forChannels($channels))->toBe($perMinute);
})->with([
    [0, 60], [2, 60], [3, 600], [2000, 600], [2001, 1200], [50000, 1200],
]);

it('gives the API the workspace\'s tier and moves it up as channels are connected', function () {
    [$user, $team] = $this->apiWorkspace();
    $this->fakePlatform();
    $key = $this->apiKey($user, $team);

    $this->fakeChannel($team);
    $this->api($key, 'GET', 'workspace')->assertOk()->assertHeader('RateLimit-Limit', '60');

    $this->fakeChannel($team);
    $this->fakeChannel($team);
    Cache::forget("rate-tier:channels:{$team->id}");

    $this->api($key, 'GET', 'workspace')->assertOk()->assertHeader('RateLimit-Limit', '600');
});

it('counts a disconnected channel out', function () {
    [, $team] = $this->apiWorkspace();
    $this->fakePlatform();

    $this->fakeChannel($team);
    $this->fakeChannel($team);
    $this->fakeChannel($team, ['disconnected_at' => now()]);

    expect(RateTier::perMinute($team))->toBe(60)
        ->and(RateTier::heavyPerSecond($team))->toBe(6);
});

it('lets one configured number replace the tiers', function () {
    [$user, $team] = $this->apiWorkspace();
    config(['api.rate_limits.standard' => 5]);

    $this->api($this->apiKey($user, $team), 'GET', 'workspace')->assertOk()->assertHeader('RateLimit-Limit', '5');
});
