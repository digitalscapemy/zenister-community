<?php

use App\Api\ApiScope;
use App\Api\PublicId;
use App\Entitlements\Entitlements;
use App\Entitlements\Limit;
use App\Enums\TeamRole;
use App\Models\ApiKey;
use App\Models\User;
use Carbon\CarbonImmutable;
use Tests\Feature\Api\Support\UsesApi;

uses(UsesApi::class);

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2026-11-18 02:00:00', 'UTC'));

    [$this->user, $this->team] = $this->apiWorkspace();
    $this->team->forceFill(['timezone' => 'Asia/Kuala_Lumpur'])->save();
    $this->key = $this->apiKey($this->user, $this->team, [ApiScope::WorkspaceRead, ApiScope::MembersRead], name: 'Production server');
});

/*
| E01 · GET /workspace
*/
it('tells which workspace and which key a request works with', function () {
    $key = ApiKey::query()->sole();

    $this->api($this->key, 'GET', 'workspace')->assertOk()->assertExactJson([
        'id' => PublicId::encode(PublicId::WORKSPACE, $this->team->id),
        'name' => $this->team->name,
        'timezone' => 'Asia/Kuala_Lumpur',
        'locale' => 'en',
        'now' => '2026-11-18T02:00:00Z',
        'credential' => [
            'type' => 'api_key',
            'id' => PublicId::encode(PublicId::API_KEY, $key->id),
            'name' => 'Production server',
            'livemode' => true,
            'scopes' => ['workspace:read', 'members:read'],
            'sets' => null,
            'expires_at' => null,
        ],
        'created_at' => '2026-11-18T02:00:00Z',
    ]);

    $this->api($this->apiKey($this->user, $this->team, live: false, expiresAt: now()->addDays(30)), 'GET', 'workspace')
        ->assertOk()
        ->assertJsonPath('credential.livemode', false)
        ->assertJsonPath('credential.expires_at', '2026-12-18T02:00:00Z');
});

/*
| E02 · GET /usage
*/
it('reports usage against the plan from the same meters the app uses', function () {
    $this->fakePlatform();
    $this->fakeMedia();
    $channel = $this->fakeChannel($this->team);
    $this->scheduled($this->user, $this->team, [$channel]);

    $history = app(Entitlements::class)->for($this->team)->limit(Limit::InsightsHistoryDays);

    $this->api($this->key, 'GET', 'usage')->assertOk()->assertExactJson([
        // How far back insights go is a property of the plan, not a meter: it is not under `limits`.
        'plan' => ['name' => 'Free', 'status' => 'active', 'trial_ends_at' => null, 'current_period_ends_at' => null, 'insights_history_days' => $history],
        // Months start at midnight in the workspace's timezone (Asia/Kuala_Lumpur, UTC+8).
        'period' => ['from' => '2026-10-31T16:00:00Z', 'to' => '2026-11-30T16:00:00Z'],
        'limits' => [
            'channels' => ['used' => 1, 'allowed' => 3],
            'members' => ['used' => 1, 'allowed' => 1],
            'posts_per_month' => ['used' => 1, 'allowed' => 1000],
            'media_storage_bytes' => ['used' => 0, 'allowed' => 1024 ** 3],
            'active_flows' => ['used' => 0, 'allowed' => 1],
            // Unlimited, and this very call is counted.
            'api_calls_per_month' => ['used' => 1, 'allowed' => null],
            // Workspaces the owner owns in all: their personal one and this one.
            'workspaces' => ['used' => 2, 'allowed' => 1],
        ],
        // Every Free workspace has MCP (2026-11-25) and the Inbox (2026-11-27).
        'features' => ['inbox' => true, 'insights' => false, 'api' => true, 'mcp' => true],
    ]);
});

/*
| E03 · GET /members
*/
it('lists the members of the workspace by name', function () {
    $this->user->forceFill(['name' => 'Mira Owner', 'email' => 'mira@example.com'])->save();

    $zed = $this->member($this->team, TeamRole::Editor);
    $zed->forceFill(['name' => 'Zed Editor', 'email' => 'zed@example.com'])->save();

    $this->travel(1)->hours();

    $ada = $this->member($this->team, TeamRole::Viewer);
    $ada->forceFill(['name' => 'Ada Viewer', 'email' => 'ada@example.com'])->save();

    // Somebody in another workspace.
    $this->apiWorkspace();

    $this->api($this->key, 'GET', 'members')->assertOk()->assertExactJson([
        'data' => [
            ['id' => PublicId::encode(PublicId::MEMBER, $ada->id), 'name' => 'Ada Viewer', 'email' => 'ada@example.com', 'role' => 'viewer', 'sets' => null, 'joined_at' => '2026-11-18T03:00:00Z', 'last_active_at' => null],
            ['id' => PublicId::encode(PublicId::MEMBER, $this->user->id), 'name' => 'Mira Owner', 'email' => 'mira@example.com', 'role' => 'owner', 'sets' => null, 'joined_at' => '2026-11-18T02:00:00Z', 'last_active_at' => null],
            ['id' => PublicId::encode(PublicId::MEMBER, $zed->id), 'name' => 'Zed Editor', 'email' => 'zed@example.com', 'role' => 'editor', 'sets' => null, 'joined_at' => '2026-11-18T02:00:00Z', 'last_active_at' => null],
        ],
        'next_cursor' => null,
    ]);

    expect($this->api($this->key, 'GET', 'members?role=editor,viewer')->json('data.*.name'))->toBe(['Ada Viewer', 'Zed Editor'])
        ->and($this->api($this->key, 'GET', 'members?sort=-joined_at')->json('data.0.name'))->toBe('Ada Viewer');

    $this->api($this->key, 'GET', 'members?role=boss')->assertUnprocessable()->assertJsonPath('errors.0.field', 'role');
});

it('pages members and never shows more of a member than name, email and role', function () {
    foreach (['Bea', 'Cal', 'Dee'] as $name) {
        User::query()->whereKey($this->member($this->team, TeamRole::Editor)->id)->update(['name' => $name]);
    }

    $this->user->forceFill(['name' => 'Abe'])->save();

    $first = $this->api($this->key, 'GET', 'members?limit=2')->assertOk();
    $second = $this->api($this->key, 'GET', 'members?limit=2&cursor='.$first->json('next_cursor'))->assertOk();

    expect([...$first->json('data.*.name'), ...$second->json('data.*.name')])->toBe(['Abe', 'Bea', 'Cal', 'Dee'])
        ->and($second->json('next_cursor'))->toBeNull()
        ->and(array_keys($first->json('data.0')))->toBe(['id', 'name', 'email', 'role', 'sets', 'joined_at', 'last_active_at']);
});
