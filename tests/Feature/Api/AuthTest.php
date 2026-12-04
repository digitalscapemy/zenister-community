<?php

use App\Api\ApiScope;
use App\Enums\TeamRole;
use App\Enums\UserStatus;
use App\Models\ApiKey;
use App\Models\Post;
use Carbon\CarbonImmutable;
use Tests\Feature\Api\Support\UsesApi;

uses(UsesApi::class);

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2026-11-18 02:00:00', 'UTC'));

    [$this->user, $this->team] = $this->apiWorkspace();
    $this->fakePlatform();
    $this->fakeMedia();
    $this->channel = $this->fakeChannel($this->team, ['name' => 'Ada on X']);
    $this->key = $this->apiKey($this->user, $this->team);
});

/*
| Credentials
*/
it('refuses a request without a key', function () {
    $this->getJson('/api/v1/workspace')
        ->assertUnauthorized()
        ->assertHeader('Content-Type', 'application/problem+json')
        ->assertHeader('WWW-Authenticate', 'Bearer')
        ->assertJsonPath('code', 'missing_credentials')
        ->assertJsonPath('status', 401)
        ->assertJsonPath('type', 'https://zenister.ai/problems/missing_credentials');
});

it('refuses a key it does not know, and anything that is not a key', function (string $header) {
    $this->getJson('/api/v1/workspace', ['Authorization' => $header])
        ->assertUnauthorized()
        ->assertJsonPath('code', 'invalid_credentials');
})->with([
    'unknown key' => 'Bearer zen_live_'.str_repeat('a', 40),
    'wrong shape' => 'Bearer not-a-key',
    'basic auth' => 'Basic dXNlcjpwYXNz',
]);

it('answers a valid key with its workspace', function () {
    $this->api($this->key, 'GET', 'workspace')
        ->assertOk()
        ->assertJsonPath('name', $this->team->name)
        ->assertJsonPath('credential.type', 'api_key')
        ->assertJsonPath('credential.livemode', true);
});

it('stores only the hash of a key', function () {
    $row = ApiKey::query()->sole();

    expect($row->token_hash)->toBe(hash('sha256', $this->key))
        ->and(json_encode($row->getAttributes()))->not->toContain($this->key)
        ->and($row->masked())->toBe(substr($this->key, 0, 13).'…'.substr($this->key, -4));
});

it('refuses a revoked key', function () {
    ApiKey::query()->sole()->forceFill(['revoked_at' => now()])->save();

    $this->api($this->key, 'GET', 'workspace')
        ->assertUnauthorized()
        ->assertJsonPath('code', 'invalid_credentials');
});

it('refuses an expired key and says when it expired', function () {
    $key = $this->apiKey($this->user, $this->team, expiresAt: now()->subDay());

    $this->api($key, 'GET', 'workspace')
        ->assertUnauthorized()
        ->assertJsonPath('code', 'credentials_expired')
        ->assertJsonPath('expired_at', '2026-11-17T02:00:00Z');

    $this->api($this->apiKey($this->user, $this->team, expiresAt: now()->addDay()), 'GET', 'workspace')->assertOk();
});

it('refuses the key of a suspended member', function () {
    $this->user->forceFill(['status' => UserStatus::Suspended])->save();

    $this->api($this->key, 'GET', 'workspace')
        ->assertUnauthorized()
        ->assertJsonPath('code', 'invalid_credentials');
});

it('refuses every key when the plan has no API access', function () {
    $this->allowApi($this->team, enabled: false);

    $this->api($this->key, 'GET', 'workspace')
        ->assertStatus(402)
        ->assertHeader('Content-Type', 'application/problem+json')
        ->assertJsonPath('code', 'feature_not_in_plan')
        ->assertJsonPath('feature', 'api')
        ->assertJsonStructure(['request_id', 'instance', 'upgrade_url']);
});

it('remembers when a key was last used, at most once a minute', function () {
    $this->api($this->key, 'GET', 'workspace')->assertOk();

    $first = ApiKey::query()->sole()->last_used_at;
    expect($first?->toIso8601String())->toBe(now()->toIso8601String());

    $this->travel(20)->seconds();
    $this->api($this->key, 'GET', 'workspace')->assertOk();
    expect(ApiKey::query()->sole()->last_used_at->equalTo($first))->toBeTrue();

    $this->travel(2)->minutes();
    $this->api($this->key, 'GET', 'workspace')->assertOk();
    expect(ApiKey::query()->sole()->last_used_at->greaterThan($first))->toBeTrue();
});

/*
| Scopes
*/
it('asks for exactly one scope per endpoint', function (string $method, string $path, ApiScope $needed) {
    $others = array_values(array_filter(ApiScope::available(), fn (ApiScope $scope) => $scope !== $needed));

    $path = str_replace(['{channel}', '{id}'], [$this->chId($this->channel->id), 'x'], $path);

    $this->api($this->apiKey($this->user, $this->team, $others), $method, $path)
        ->assertForbidden()
        ->assertJsonPath('code', 'insufficient_scope')
        ->assertJsonPath('required_scope', $needed->value);

    // With only that scope the request gets past the scope check.
    $response = $this->api($this->apiKey($this->user, $this->team, [$needed]), $method, $path);

    expect($response->json('code'))->not->toBe('insufficient_scope');
})->with([
    ['GET', 'workspace', ApiScope::WorkspaceRead],
    ['GET', 'usage', ApiScope::WorkspaceRead],
    ['GET', 'members', ApiScope::MembersRead],
    ['GET', 'channels', ApiScope::ChannelsRead],
    ['GET', 'channels/{channel}', ApiScope::ChannelsRead],
    ['GET', 'channels/{channel}/health', ApiScope::ChannelsRead],
    ['GET', 'channels/{channel}/options', ApiScope::ChannelsRead],
    ['POST', 'channels/{channel}/pause', ApiScope::ChannelsWrite],
    ['POST', 'channels/{channel}/resume', ApiScope::ChannelsWrite],
    ['POST', 'channels/{channel}/check', ApiScope::ChannelsWrite],
    ['POST', 'media', ApiScope::MediaWrite],
    ['POST', 'media/{id}/complete', ApiScope::MediaWrite],
    ['GET', 'media/{id}', ApiScope::MediaRead],
    ['GET', 'posts', ApiScope::PostsRead],
    ['POST', 'posts/validate', ApiScope::PostsRead],
    ['GET', 'posts/{id}', ApiScope::PostsRead],
    ['POST', 'posts', ApiScope::PostsWrite],
    ['PATCH', 'posts/{id}', ApiScope::PostsWrite],
    ['DELETE', 'posts/{id}', ApiScope::PostsWrite],
    ['POST', 'posts/{id}/publish', ApiScope::PostsWrite],
    ['POST', 'posts/{id}/retry', ApiScope::PostsWrite],
    ['POST', 'posts/{id}/duplicate', ApiScope::PostsWrite],
    ['GET', 'post_targets', ApiScope::PostsRead],
    ['PATCH', 'post_targets/{id}', ApiScope::PostsWrite],
]);

/*
| The role ceiling: a key never does more than the member who created it
*/
it('lets a contributor\'s key save a draft but not schedule or publish', function () {
    $contributor = $this->member($this->team, TeamRole::Contributor);
    $key = $this->apiKey($contributor, $this->team);
    $target = ['channel_id' => $this->chId($this->channel->id)];

    $draft = $this->api($key, 'POST', 'posts', ['text' => 'A draft', 'targets' => [$target], 'schedule' => ['mode' => 'draft']])
        ->assertCreated()
        ->assertJsonPath('status', 'draft');

    $this->api($key, 'POST', 'posts', ['text' => 'Now', 'targets' => [$target], 'schedule' => ['mode' => 'now']])
        ->assertForbidden()
        ->assertJsonPath('code', 'role_forbidden')
        ->assertJsonPath('required_role', 'editor');

    $this->api($key, 'POST', 'posts/'.$draft->json('id').'/publish')
        ->assertForbidden()
        ->assertJsonPath('code', 'role_forbidden');

    // Nothing was left behind by the refused request.
    expect(Post::query()->count())->toBe(1);
});

it('lets a viewer\'s key read but not write, whatever scopes it has', function () {
    $viewer = $this->member($this->team, TeamRole::Viewer);
    $key = $this->apiKey($viewer, $this->team);

    $this->api($key, 'GET', 'posts')->assertOk();
    $this->api($key, 'GET', 'channels')->assertOk();

    $this->api($key, 'POST', 'posts', ['text' => 'Hi', 'schedule' => ['mode' => 'draft']])
        ->assertForbidden()
        ->assertJsonPath('code', 'role_forbidden')
        ->assertJsonPath('required_role', 'contributor');

    $this->api($key, 'POST', 'media', ['filename' => 'a.jpg', 'content_type' => 'image/jpeg', 'size_bytes' => 10])
        ->assertForbidden()
        ->assertJsonPath('code', 'role_forbidden');

    $this->api($key, 'POST', 'channels/'.$this->chId($this->channel->id).'/pause')
        ->assertForbidden()
        ->assertJsonPath('code', 'role_forbidden')
        ->assertJsonPath('required_role', 'admin');
});

it('follows the member\'s role when it changes after the key was made', function () {
    $editor = $this->member($this->team, TeamRole::Editor);
    $key = $this->apiKey($editor, $this->team);
    $body = ['text' => 'Hi', 'targets' => [['channel_id' => $this->chId($this->channel->id)]], 'schedule' => ['mode' => 'at', 'at' => '2026-12-01T01:00:00Z']];

    $this->api($key, 'POST', 'posts', $body)->assertCreated()->assertJsonPath('status', 'scheduled');

    $this->team->members()->updateExistingPivot($editor->id, ['role' => TeamRole::Viewer->value]);

    $this->api($key, 'POST', 'posts', $body)->assertForbidden()->assertJsonPath('code', 'role_forbidden');
});

it('stops working when the member who made the key leaves the workspace', function () {
    $editor = $this->member($this->team, TeamRole::Editor);
    $key = $this->apiKey($editor, $this->team);

    $this->team->members()->detach($editor->id);

    $this->api($key, 'GET', 'posts')
        ->assertForbidden()
        ->assertJsonPath('code', 'role_forbidden');
});

/*
| One key = one workspace
*/
it('never reaches into another workspace', function () {
    [$other, $otherTeam] = $this->apiWorkspace();
    $otherChannel = $this->fakeChannel($otherTeam, ['name' => 'Their channel']);
    $otherPost = $this->draft($other, $otherTeam, [$otherChannel], 'Their post');
    $otherTarget = $this->target($otherPost);

    $this->api($this->key, 'GET', 'workspace')->assertJsonPath('name', $this->team->name);

    $this->api($this->key, 'GET', 'channels')->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.name', 'Ada on X');
    $this->api($this->key, 'GET', 'posts')->assertOk()->assertJsonCount(0, 'data');
    $this->api($this->key, 'GET', 'post_targets')->assertOk()->assertJsonCount(0, 'data');
    $this->api($this->key, 'GET', 'members')->assertOk()->assertJsonCount(1, 'data');

    foreach ([
        ['GET', 'channels/'.$this->chId($otherChannel->id)],
        ['POST', 'channels/'.$this->chId($otherChannel->id).'/pause'],
        ['GET', 'posts/'.$this->postId($otherPost->id)],
        ['PATCH', 'posts/'.$this->postId($otherPost->id), ['text' => 'Mine now']],
        ['DELETE', 'posts/'.$this->postId($otherPost->id)],
        ['POST', 'posts/'.$this->postId($otherPost->id).'/publish'],
        ['POST', 'posts/'.$this->postId($otherPost->id).'/duplicate'],
        ['PATCH', 'post_targets/'.$this->targetId($otherTarget->id), ['text' => 'Mine now']],
    ] as $call) {
        $this->api($this->key, $call[0], $call[1], $call[2] ?? [])
            ->assertNotFound()
            ->assertJsonPath('code', 'resource_not_found');
    }

    // Another workspace's channel cannot be put on a post.
    $this->api($this->key, 'POST', 'posts', ['text' => 'Hi', 'targets' => [['channel_id' => $this->chId($otherChannel->id)]], 'schedule' => ['mode' => 'draft']])
        ->assertUnprocessable()
        ->assertJsonPath('code', 'validation_failed')
        ->assertJsonPath('errors.0.field', 'targets[0].channel_id')
        ->assertJsonPath('errors.0.code', 'unknown_reference');

    expect($otherPost->fresh()->body)->toBe('Their post')
        ->and($otherChannel->fresh()->status->value)->toBe('active')
        ->and(Post::query()->count())->toBe(1);
});
