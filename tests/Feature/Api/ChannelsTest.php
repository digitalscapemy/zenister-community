<?php

use App\Api\PublicId;
use App\Connectors\Exceptions\PermanentError;
use App\Enums\ChannelStatus;
use App\Models\Channel;
use Carbon\CarbonImmutable;
use Tests\Feature\Api\Support\UsesApi;

uses(UsesApi::class);

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2026-11-18 02:00:00', 'UTC'));

    [$this->user, $this->team] = $this->apiWorkspace();
    $this->fakePlatform();
    $this->fakeMedia();
    $this->channel = $this->fakeChannel($this->team, ['name' => 'Ada on X', 'handle' => '@ada', 'connected_by' => $this->user->id]);
    $this->key = $this->apiKey($this->user, $this->team);
    $this->path = 'channels/'.$this->chId($this->channel->id);
});

/*
| E06, E07 · read
*/
it('shows a channel without anything of its credentials but when the token runs out', function () {
    $response = $this->api($this->key, 'GET', $this->path)->assertOk()->assertExactJson([
        'id' => $this->chId($this->channel->id),
        'platform' => 'x',
        'account_type' => 'profile',
        'name' => 'Ada on X',
        'handle' => '@ada',
        'avatar_url' => null,
        'profile_url' => null,
        'status' => 'active',
        'sets' => null,
        'capabilities' => ['publish' => true, 'inbox' => [], 'insights' => true],
        'token_expires_at' => '2027-11-18T02:00:00Z',
        'connected_at' => '2026-11-18T02:00:00Z',
        'connected_by' => PublicId::encode(PublicId::MEMBER, $this->user->id),
        'last_published_at' => null,
        'created_at' => '2026-11-18T02:00:00Z',
        'updated_at' => '2026-11-18T02:00:00Z',
    ]);

    expect($response->getContent())->not->toContain('x-access')->not->toContain('x-refresh');
});

it('lists channels by name, with filters and search', function () {
    $this->travel(1)->hours();
    $paused = $this->fakeChannel($this->team, ['name' => 'Zed on X', 'handle' => '@zed', 'status' => ChannelStatus::Paused]);
    $gone = $this->fakeChannel($this->team, ['name' => 'Gone', 'disconnected_at' => now()]);

    expect($this->api($this->key, 'GET', 'channels')->assertOk()->assertJsonPath('next_cursor', null)->json('data.*.name'))->toBe(['Ada on X', 'Zed on X'])
        ->and($this->api($this->key, 'GET', 'channels?sort=-connected_at')->json('data.*.name'))->toBe(['Zed on X', 'Ada on X'])
        ->and($this->api($this->key, 'GET', 'channels?status=paused')->json('data.*.name'))->toBe(['Zed on X'])
        ->and($this->api($this->key, 'GET', 'channels?status=active,paused')->json('data.*.name'))->toBe(['Ada on X', 'Zed on X'])
        ->and($this->api($this->key, 'GET', 'channels?platform=x')->json('data'))->toHaveCount(2)
        ->and($this->api($this->key, 'GET', 'channels?platform=bluesky')->json('data'))->toBe([])
        ->and($this->api($this->key, 'GET', 'channels?q=ZED')->json('data.*.name'))->toBe(['Zed on X'])
        ->and($this->api($this->key, 'GET', 'channels?q=@ada')->json('data.*.name'))->toBe(['Ada on X']);

    $first = $this->api($this->key, 'GET', 'channels?limit=1')->assertOk();
    expect($this->api($this->key, 'GET', 'channels?limit=1&cursor='.$first->json('next_cursor'))->json('data.*.name'))->toBe(['Zed on X']);

    $this->api($this->key, 'GET', 'channels?platform=myspace')->assertUnprocessable()->assertJsonPath('errors.0.field', 'platform');
    $this->api($this->key, 'GET', 'channels?status=broken')->assertUnprocessable()->assertJsonPath('errors.0.field', 'status');

    // A disconnected channel does not exist for the API.
    $this->api($this->key, 'GET', 'channels/'.$this->chId($gone->id))->assertNotFound()->assertJsonPath('code', 'resource_not_found');
    expect($paused->fresh()->status)->toBe(ChannelStatus::Paused);
});

/*
| E09 · health, E10 · options
*/
it('reports a channel\'s health from what is stored', function () {
    $published = $this->scheduled($this->user, $this->team, [$this->channel]);
    $this->makeDue($published);
    $this->tick();

    $this->fake->on('publish', new PermanentError('Rejected.'));
    $this->makeDue($this->scheduled($this->user, $this->team, [$this->channel], text: 'Will fail'));
    $this->tick();

    $this->api($this->key, 'GET', "{$this->path}/health")->assertOk()
        ->assertJsonPath('channel_id', $this->chId($this->channel->id))
        ->assertJsonPath('status', 'active')
        ->assertJsonPath('checked_at', null)
        ->assertJsonPath('checks.0', ['name' => 'token', 'status' => 'ok', 'detail' => 'Expires in 365 days.'])
        ->assertJsonPath('checks.2', ['name' => 'recent_publishes', 'status' => 'warning', 'detail' => '1 of 2 failed in the last 7 days.'])
        ->assertJsonPath('publish_failure_rate_7d', 0.5)
        ->assertJsonPath('missing_permissions', []);

    $this->channel->markReconnectRequired('token_revoked', 'The token was revoked.');

    $this->api($this->key, 'GET', "{$this->path}/health")->assertOk()
        ->assertJsonPath('status', 'reconnect_required')
        ->assertJsonPath('checks.0', ['name' => 'token', 'status' => 'error', 'detail' => 'The token was revoked.']);

    expect($published->fresh()->status->value)->toBe('published');
});

it('reads a channel\'s limits and options from its connector', function () {
    $this->fake->textMax = 500;

    $this->api($this->key, 'GET', "{$this->path}/options")->assertOk()
        ->assertJsonPath('channel_id', $this->chId($this->channel->id))
        ->assertJsonPath('platform', 'x')
        ->assertJsonPath('fetched_at', '2026-11-18T02:00:00Z')
        ->assertJsonPath('features', ['thread' => true])
        ->assertJsonPath('post_types.0.key', 'feed')
        ->assertJsonPath('post_types.0.text_max', 500)
        ->assertJsonPath('post_types.0.media_max', 4)
        ->assertJsonPath('fields', []);
});

/*
| Pause, resume, check
*/
it('pauses and resumes a channel, and writes both to the audit log', function () {
    $this->api($this->key, 'POST', "{$this->path}/pause")->assertOk()->assertJsonPath('status', 'paused')->assertJsonPath('id', $this->chId($this->channel->id));

    expect($this->channel->fresh()->status)->toBe(ChannelStatus::Paused)
        ->and(auditEntry('channel.paused')?->actor_id)->toBe($this->user->id);

    $this->api($this->key, 'POST', "{$this->path}/pause")
        ->assertConflict()
        ->assertJsonPath('code', 'invalid_state')
        ->assertJsonPath('current_status', 'paused')
        ->assertJsonPath('allowed_statuses', ['active']);

    $this->api($this->key, 'POST', "{$this->path}/resume")->assertOk()->assertJsonPath('status', 'active');

    expect(auditEntry('channel.resumed'))->not->toBeNull();

    $this->api($this->key, 'POST', "{$this->path}/resume")->assertConflict()->assertJsonPath('allowed_statuses', ['paused']);
});

it('holds a post scheduled for a channel that was paused through the API', function () {
    $this->api($this->key, 'POST', "{$this->path}/pause")->assertOk();

    $this->api($this->key, 'POST', 'posts', [
        'text' => 'Waits',
        'targets' => [['channel_id' => $this->chId($this->channel->id)]],
        'schedule' => ['mode' => 'at', 'at' => '2026-12-01T01:00:00Z'],
    ])->assertCreated()
        ->assertJsonPath('status', 'scheduled')
        ->assertJsonPath('targets.0.status', 'scheduled')
        ->assertJsonPath('targets.0.hold.reason', 'channel_paused');
});

it('asks the platform whether the connection still works', function () {
    $this->api($this->key, 'POST', "{$this->path}/check")->assertOk()
        ->assertJsonPath('status', 'active')
        ->assertJsonPath('checked_at', '2026-11-18T02:00:00Z')
        ->assertJsonPath('checks.1', ['name' => 'last_check', 'status' => 'ok', 'detail' => null]);

    expect($this->channel->fresh()->last_health_check_at)->not->toBeNull();
});

it('does not let a test key change a real channel', function () {
    $test = $this->apiKey($this->user, $this->team, live: false);

    $this->api($test, 'GET', $this->path)->assertOk()->assertJsonPath('status', 'active');

    $this->api($test, 'POST', "{$this->path}/pause")
        ->assertForbidden()
        ->assertJsonPath('code', 'live_key_required');

    $this->api($test, 'POST', "{$this->path}/check")
        ->assertForbidden()
        ->assertJsonPath('code', 'live_key_required');

    $this->api($test, 'GET', "{$this->path}/health")->assertOk();

    expect(Channel::query()->findOrFail($this->channel->id)->status)->toBe(ChannelStatus::Active);
});
