<?php

use App\Connectors\Runtime\ChannelContext;
use App\Connectors\Runtime\ChannelProfile;
use App\Connectors\Runtime\ConnectorException;
use App\Connectors\Runtime\ErrorKind;
use App\Connectors\X\XConnector;
use App\Enums\ChannelStatus;
use App\Enums\TeamRole;
use App\Mcp\Tools\CheckChannelHealth;
use App\Mcp\Tools\CreatePost;
use App\Mcp\Tools\GetChannelOptions;
use App\Mcp\Tools\GetWorkspace;
use App\Mcp\Tools\ListChannels;
use App\Mcp\Tools\ListPosts;
use App\Mcp\Tools\ValidatePost;
use App\Models\Channel;
use App\Models\Post;
use Carbon\CarbonImmutable;
use Tests\Feature\Mcp\Support\UsesMcp;
use Tests\Feature\Posts\Support\FakeConnector;

uses(UsesMcp::class);

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2026-11-18 02:00:00', 'UTC'));

    [$this->user, $this->team] = $this->mcpWorkspace();
    $this->team->forceFill(['timezone' => 'Asia/Kuala_Lumpur'])->save();
    $this->fakePlatform();
    $this->fakeMedia();

    $this->kedai = $this->fakeChannel($this->team, ['name' => 'Kedai Kopi Aman', 'handle' => '@kedaikopiaman', 'position' => 1]);
    $this->roastery = $this->fakeChannel($this->team, ['name' => 'Aman Roastery', 'handle' => '@amanroastery', 'position' => 2]);
    $this->blue = Channel::factory()->create(['team_id' => $this->team->id, 'name' => 'Aman on Bluesky', 'handle' => '@aman.bsky.social', 'position' => 3]);

    $this->actingThroughMcp($this->user, $this->team);
});

/*
| Workspace
*/
it('describes the workspace, the time, the role and the plan', function () {
    $this->tool(GetWorkspace::class)
        ->assertOk()
        ->assertSee('Asia/Kuala_Lumpur')
        ->assertStructuredContentPaths([
            'id' => $this->team->id,
            'name' => $this->team->name,
            'timezone' => 'Asia/Kuala_Lumpur',
            'now' => '2026-11-18T02:00:00+00:00',
            'local_time' => '2026-11-18T10:00:00+08:00',
            'user.role' => 'owner',
            'can.schedule_and_publish' => true,
            'connected_channels' => 3,
            'usage.posts_per_month.used' => 0,
        ]);
});

/*
| Channels
*/
it('lists channels with their health and filters them', function () {
    $this->roastery->markReconnectRequired('token_revoked', 'The token was revoked.');

    $this->tool(ListChannels::class)
        ->assertOk()
        ->assertSee('1 of them must be reconnected')
        ->assertStructuredContentCount(3, 'data')
        ->assertStructuredContentPaths([
            'data.0.channel_id' => $this->kedai->id,
            'data.0.platform' => 'x',
            'data.0.platform_name' => 'X',
            'data.0.handle' => '@kedaikopiaman',
            'data.0.status' => 'active',
            'data.0.can_publish' => true,
            'data.1.status' => 'reconnect_required',
            'data.1.status_reason' => 'token_revoked',
            'data.1.last_health_error' => 'The token was revoked.',
            'data.1.can_publish' => false,
        ]);

    $this->tool(ListChannels::class, ['platform' => 'bluesky'])->assertStructuredContentCount(1, 'data')->assertStructuredContentPath('data.0.channel_id', $this->blue->id);
    $this->tool(ListChannels::class, ['q' => 'roast'])->assertStructuredContentCount(1, 'data')->assertStructuredContentPath('data.0.channel_id', $this->roastery->id);
    $this->tool(ListChannels::class, ['status' => 'reconnect_required'])->assertStructuredContentCount(1, 'data');
});

it('leaves disconnected channels out', function () {
    $this->roastery->forceFill(['status' => ChannelStatus::Disconnected, 'disconnected_at' => now()])->save();

    $this->tool(ListChannels::class)->assertStructuredContentCount(2, 'data');
    $this->tool(GetChannelOptions::class, ['channel' => $this->roastery->id])->assertStructuredContentPath('code', 'channel_not_found');
});

it('gives a channel\'s limits and options', function () {
    $this->tool(GetChannelOptions::class, ['channel' => $this->kedai->id])
        ->assertOk()
        ->assertStructuredContentPaths([
            'channel.channel_id' => $this->kedai->id,
            'post_types.0.key' => 'feed',
            'post_types.0.text_max' => 280,
            'post_types.0.media_max' => 4,
            'thread' => true,
        ]);
});

it('checks a channel with the platform, for those who manage channels', function () {
    $this->tool(CheckChannelHealth::class, ['channel' => '@kedaikopiaman'])
        ->assertOk()
        ->assertSee('connected and healthy')
        ->assertStructuredContentPath('healthy', true);

    expect($this->kedai->fresh()->last_health_check_at)->not->toBeNull();

    $this->actingThroughMcp($this->member($this->team, TeamRole::Editor), $this->team);

    $this->tool(CheckChannelHealth::class, ['channel' => $this->kedai->id])
        ->assertHasErrors()
        ->assertStructuredContentPath('code', 'role_forbidden');
});

it('reports a channel whose connection the platform refuses', function () {
    app()->instance(XConnector::class, new class('x') extends FakeConnector
    {
        public function health(ChannelContext $ctx): ChannelProfile
        {
            throw new ConnectorException(ErrorKind::Auth, 'The platform no longer accepts this connection.', 'token_revoked');
        }
    });

    $this->tool(CheckChannelHealth::class, ['channel' => $this->kedai->id])
        ->assertOk()
        ->assertSee('no longer accepts this connection')
        ->assertStructuredContentPaths([
            'healthy' => false,
            'channel.status' => 'reconnect_required',
        ]);
});

/*
| The ambiguous channel rule (docs/API.md section 6.4)
*/
it('returns the candidates and creates nothing when a platform matches more than one channel', function (string|array $selector) {
    $response = $this->tool(CreatePost::class, [
        'text' => 'Promo 12.12 starts tomorrow!',
        'channels' => [$selector],
        'schedule' => ['mode' => 'at', 'at' => '2026-12-11T09:00:00+08:00'],
    ]);

    $response->assertHasErrors()
        ->assertSee('matches 2 channels')
        ->assertStructuredContentPaths([
            'code' => 'ambiguous_channel',
            'status' => 422,
            'selector' => $selector,
            'candidates.0' => ['channel_id' => $this->kedai->id, 'platform' => 'x', 'name' => 'Kedai Kopi Aman', 'handle' => '@kedaikopiaman', 'status' => 'active'],
            'candidates.1' => ['channel_id' => $this->roastery->id, 'platform' => 'x', 'name' => 'Aman Roastery', 'handle' => '@amanroastery', 'status' => 'active'],
        ])
        ->assertStructuredContentCount(2, 'candidates');

    expect(Post::query()->count())->toBe(0);
})->with([
    'a platform' => ['x'],
    'another name for the platform' => ['Twitter'],
    'a platform object' => [['platform' => 'x']],
]);

it('returns the candidates for a fuzzy name that matches several channels on different platforms', function () {
    $this->tool(CreatePost::class, ['text' => 'Hello', 'channels' => ['aman']])
        ->assertHasErrors()
        ->assertStructuredContentPath('code', 'ambiguous_channel')
        ->assertStructuredContentCount(3, 'candidates');

    $this->tool(ValidatePost::class, ['text' => 'Hello', 'channels' => ['aman']])->assertStructuredContentPath('code', 'ambiguous_channel');
    $this->tool(ListPosts::class, ['channel' => 'x'])->assertStructuredContentPath('code', 'ambiguous_channel');
    $this->tool(GetChannelOptions::class, ['channel' => 'x'])->assertStructuredContentPath('code', 'ambiguous_channel');

    expect(Post::query()->count())->toBe(0);
});

it('refuses the whole call when one of several selectors is ambiguous', function () {
    $this->tool(CreatePost::class, ['text' => 'Hello', 'channels' => [$this->blue->id, 'x']])
        ->assertHasErrors()
        ->assertStructuredContentPath('code', 'ambiguous_channel');

    expect(Post::query()->count())->toBe(0);
});

it('goes ahead when a selector matches exactly one channel and says which', function (string|array $selector, string $expected) {
    $channel = $this->{$expected};

    $this->tool(CreatePost::class, ['text' => 'Hello', 'channels' => [$selector]])
        ->assertOk()
        ->assertStructuredContentPaths([
            'status' => 'draft',
            'targets.0.channel_id' => $channel->id,
            'resolved_channels.0.channel_id' => $channel->id,
            'resolved_channels.0.name' => $channel->name,
        ]);

    expect(Post::query()->sole()->targets()->sole()->channel_id)->toBe($channel->id);
})->with([
    'the only channel on a platform' => ['bluesky', 'blue'],
    'a handle' => ['@amanroastery', 'roastery'],
    'a handle without the @' => ['kedaikopiaman', 'kedai'],
    'an exact name' => ['Kedai Kopi Aman', 'kedai'],
    'part of a name' => ['roast', 'roastery'],
    'a platform with a name' => [['platform' => 'x', 'name' => 'kedai'], 'kedai'],
]);

it('says what is available when nothing matches', function () {
    $this->tool(CreatePost::class, ['text' => 'Hello', 'channels' => ['instagram']])
        ->assertHasErrors()
        ->assertStructuredContentPath('code', 'channel_not_found')
        ->assertStructuredContentPath('available', []);

    $this->tool(CreatePost::class, ['text' => 'Hello', 'channels' => ['nobody at all']])
        ->assertHasErrors()
        ->assertStructuredContentPath('code', 'channel_not_found')
        ->assertStructuredContentCount(3, 'available');

    $this->tool(CreatePost::class, ['text' => 'Hello', 'channels' => ['0199c3f2-0000-7000-8000-000000000000']])
        ->assertStructuredContentPath('code', 'channel_not_found');

    expect(Post::query()->count())->toBe(0);
});
