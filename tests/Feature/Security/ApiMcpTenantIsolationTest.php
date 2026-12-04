<?php

use App\Api\PublicId;
use App\Mcp\Tools\DeletePost;
use App\Mcp\Tools\GetPost;
use App\Mcp\Tools\PublishPost;
use App\Mcp\Tools\UpdatePost;
use App\Models\Flow;
use App\Models\Post;
use App\Models\PostMedia;
use App\Models\PostTarget;
use App\Models\WebhookEndpoint;
use App\Support\SafeHttp;
use Carbon\CarbonImmutable;
use Tests\Feature\Api\Support\UsesApi;
use Tests\Feature\Mcp\Support\UsesMcp;

uses(UsesApi::class, UsesMcp::class);

/*
| An API key and an MCP token act in one workspace. IDs that arrive in a
| request BODY (not the path) are the easy ones to forget: each of them
| must be a record of the credential's own workspace, or the request is
| refused and nothing is written.
*/

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2026-11-18 02:00:00', 'UTC'));
    SafeHttp::resolveUsing(fn (string $host) => ['93.184.216.34']);

    [$this->user, $this->team] = $this->apiWorkspace();
    $this->allowMcp($this->team);
    $this->allowApi($this->team);
    $this->fakePlatform();
    $this->library = $this->fakeMedia();
    $this->channel = $this->fakeChannel($this->team, ['name' => 'Ada on X']);
    $this->key = $this->apiKey($this->user, $this->team);

    // Another customer, with a channel, a file and a post of their own.
    [$this->stranger, $this->theirTeam] = $this->apiWorkspace();
    $this->theirChannel = $this->fakeChannel($this->theirTeam, ['name' => 'Their page']);
    $this->theirPost = $this->draft($this->stranger, $this->theirTeam, [$this->theirChannel], 'Not yours');
});

it('refuses another workspace\'s channel as a post target', function () {
    $this->api($this->key, 'POST', 'posts', [
        'text' => 'Hello',
        'targets' => [['channel_id' => $this->chId($this->theirChannel->id)]],
        'schedule' => ['mode' => 'draft'],
    ])->assertStatus(422);

    $mine = $this->draft($this->user, $this->team, [$this->channel]);

    $this->api($this->key, 'PATCH', 'posts/'.$this->postId($mine->id), [
        'targets' => [['channel_id' => $this->chId($this->channel->id)], ['channel_id' => $this->chId($this->theirChannel->id)]],
    ])->assertStatus(422);

    expect(PostTarget::query()->where('channel_id', $this->theirChannel->id)->where('team_id', $this->team->id)->count())->toBe(0)
        ->and(Post::query()->where('team_id', $this->team->id)->count())->toBe(1);
});

it('refuses another workspace\'s file as media of a post', function () {
    $theirFile = $this->library->add($this->theirTeam);

    $this->api($this->key, 'POST', 'posts', [
        'text' => 'Hello',
        'media' => [['media_id' => $this->mediaId($theirFile)]],
        'targets' => [['channel_id' => $this->chId($this->channel->id)]],
        'schedule' => ['mode' => 'draft'],
    ])->assertStatus(422);

    expect(PostMedia::query()->where('media_id', $theirFile)->count())->toBe(0);
});

it('refuses another workspace\'s channel as a webhook filter, a connect link target and a flow action', function () {
    $this->api($this->key, 'POST', 'webhooks', [
        'url' => 'https://hooks.example.com/zenister',
        'events' => ['post.published'],
        'channel_ids' => [$this->chId($this->theirChannel->id)],
    ])->assertStatus(422);

    expect(WebhookEndpoint::query()->count())->toBe(0);

    $this->api($this->key, 'POST', 'connect_links', ['reconnect_channel_id' => $this->chId($this->theirChannel->id)])
        ->assertStatus(422);

    $this->api($this->key, 'POST', 'flows', [
        'name' => 'Borrowed channel',
        'trigger' => ['type' => 'post_published', 'config' => ['channel_ids' => [$this->chId($this->theirChannel->id)]]],
        'actions' => [['type' => 'create_post', 'config' => ['mode' => 'draft', 'channel_ids' => [$this->chId($this->theirChannel->id)], 'text_template' => 'Hi']]],
    ])->assertStatus(422);

    expect(Flow::query()->count())->toBe(0);
});

it('does not find another workspace\'s records by the ID in the path', function () {
    $theirTarget = $this->target($this->theirPost);

    $this->api($this->key, 'GET', 'posts/'.$this->postId($this->theirPost->id))->assertNotFound();
    $this->api($this->key, 'DELETE', 'posts/'.$this->postId($this->theirPost->id))->assertNotFound();
    $this->api($this->key, 'PATCH', 'post_targets/'.$this->targetId($theirTarget->id), ['text' => 'Mine now'])->assertNotFound();
    $this->api($this->key, 'GET', 'channels/'.$this->chId($this->theirChannel->id))->assertNotFound();
    $this->api($this->key, 'DELETE', 'channels/'.$this->chId($this->theirChannel->id))->assertNotFound();
    $this->api($this->key, 'PUT', 'channels/'.$this->chId($this->theirChannel->id).'/queue_slots', ['slots' => [['weekday' => 1, 'time' => '09:00']]])->assertNotFound();
    $this->api($this->key, 'GET', 'post_targets?post_id='.$this->postId($this->theirPost->id))->assertOk()->assertJsonCount(0, 'data');
    $this->api($this->key, 'GET', 'posts?channel_id='.$this->chId($this->theirChannel->id))->assertOk()->assertJsonCount(0, 'data');

    expect($this->theirPost->fresh())->not->toBeNull()
        ->and($theirTarget->fresh()->body_override)->toBeNull()
        ->and($this->theirChannel->fresh()->disconnected_at)->toBeNull();
});

it('does not let a member API reach a member or an invitation of another workspace', function () {
    $this->api($this->key, 'PATCH', 'members/'.PublicId::encode(PublicId::MEMBER, $this->stranger->id), ['role' => 'viewer'])->assertNotFound();
    $this->api($this->key, 'DELETE', 'members/'.PublicId::encode(PublicId::MEMBER, $this->stranger->id))->assertNotFound();

    expect($this->stranger->fresh()->belongsToTeam($this->theirTeam))->toBeTrue();
});

it('keeps posts made with a test API key out of reach of MCP tools', function () {
    $testKey = $this->apiKey($this->user, $this->team, live: false);

    $id = $this->api($testKey, 'POST', 'posts', [
        'text' => 'Only a test',
        'targets' => [['channel_id' => $this->chId($this->channel->id)]],
        'schedule' => ['mode' => 'draft'],
    ])->assertCreated()->json('id');

    $uuid = $this->uuid(PublicId::POST, $id);

    $this->actingThroughMcp($this->user, $this->team);

    foreach ([GetPost::class, PublishPost::class, DeletePost::class] as $tool) {
        $this->tool($tool, ['post_id' => $uuid])->assertHasErrors()->assertStructuredContentPath('code', 'not_found');
    }

    $this->tool(UpdatePost::class, ['post_id' => $uuid, 'text' => 'Changed'])->assertHasErrors()->assertStructuredContentPath('code', 'not_found');

    expect(Post::query()->find($uuid)?->body)->toBe('Only a test');
});
