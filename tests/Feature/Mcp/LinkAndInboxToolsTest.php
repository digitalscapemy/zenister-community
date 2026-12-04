<?php

use App\Api\UploadLinks\UploadLink;
use App\Entitlements\Entitlements;
use App\Entitlements\Feature;
use App\Entitlements\Limit;
use App\Entitlements\TeamEntitlements;
use App\Enums\TeamRole;
use App\Http\Controllers\Api\Hosted\UploadLinkController;
use App\Inbox\ThreadStatus;
use App\Jobs\Inbox\SyncInboxJob;
use App\Mcp\OAuth\Scopes;
use App\Mcp\Tools\CreateConnectLink;
use App\Mcp\Tools\CreateMediaUploadLink;
use App\Mcp\Tools\GetBestTimes;
use App\Mcp\Tools\GetMediaUploadLink;
use App\Mcp\Tools\ListThreads;
use App\Mcp\Tools\SyncInbox;
use App\Mcp\Tools\UpdateThread;
use App\Models\InboxThread;
use App\Models\Media;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Laravel\Mcp\Server\Testing\TestResponse as ToolResponse;
use Tests\Feature\Inbox\Support\UsesInbox;
use Tests\Feature\Insights\SeedsInsights;
use Tests\Feature\Mcp\Support\UsesMcp;
use Tests\Feature\Media\UploadsMedia;
use Tests\Feature\Posts\Support\RealChannels;

uses(UsesMcp::class, RealChannels::class, UsesInbox::class, SeedsInsights::class, UploadsMedia::class);

/*
| The tools for connect links, media upload links, changing a conversation
| and the best times to post: what each does, and that the scope, the role
| and the plan are asked every time.
*/

beforeEach(function () {
    // A Wednesday, 10:00 in Kuala Lumpur.
    $this->travelTo(CarbonImmutable::parse('2026-11-18 02:00:00', 'UTC'));
    Http::preventStrayRequests();
    Storage::fake('media');

    [$this->user, $this->team] = $this->workspace();
    $this->team->forceFill(['timezone' => 'Asia/Kuala_Lumpur'])->save();

    $this->everything = function (array $without = [], array $with = []) {
        $this->planFor($this->team->refresh(), [
            Feature::Mcp->value => true,
            Feature::Inbox->value => true,
            Feature::Insights->value => true,
            Limit::ApiCallsMonthly->value => null,
            Limit::PostsMonthly->value => null,
            Limit::InsightsHistoryDays->value => 365,
            TeamEntitlements::CONNECTORS => '*',
            ...array_fill_keys($without, false),
            ...$with,
        ]);
        app(Entitlements::class)->flush();
    };
    ($this->everything)();

    $this->fakePlatform();
    $this->channel = $this->fakeChannel($this->team, ['name' => 'Ada on X', 'handle' => '@ada']);

    $this->actingThroughMcp($this->user, $this->team);
    $this->as = fn (TeamRole $role, ?array $scopes = null) => $this->actingThroughMcp($this->member($this->team, $role), $this->team, $scopes);
    $this->upgrade = url("/settings/workspaces/{$this->team->slug}/billing").'#plans';

    // What a tool answered, to read a value out of it (the link, an ID).
    $this->content = fn (ToolResponse $response): array => (fn () => $this->structuredContent())->call($response);
});

/*
| create_connect_link
*/
it('gives a signed link to connect a platform, which a signed-in member opens', function () {
    $response = $this->tool(CreateConnectLink::class, ['platform' => 'x'])
        ->assertOk()
        ->assertSee('connect')
        ->assertStructuredContentPath('platform', 'x')
        ->assertStructuredContentPath('workspace', $this->team->name)
        ->assertStructuredContentPath('requires_sign_in', true)
        ->assertStructuredContentPath('reconnects', null)
        ->assertStructuredContentPath('expires_at', '2026-11-18T02:30:00+00:00')
        ->assertStructuredContentPath('local_time', '2026-11-18T10:30:00+08:00')
        ->assertStructuredContentPath('next', 'list_channels');

    $url = ($this->content)($response)['url'];
    parse_str((string) parse_url($url, PHP_URL_QUERY), $query);

    expect(parse_url($url, PHP_URL_PATH))->toBe('/connect-links/x')
        ->and(array_keys($query))->toEqualCanonicalizing(['workspace', 'expires', 'signature']);

    // The link signs nobody in; a member who may connect goes on to the normal start.
    $path = parse_url($url, PHP_URL_PATH).'?'.parse_url($url, PHP_URL_QUERY);

    $this->get($path)->assertRedirect(route('login'));
    $this->actingAs($this->member($this->team, TeamRole::Editor))->get($path)->assertForbidden();
    $this->actingAs($this->user)->get($path)->assertRedirect(route('connect.redirect', ['platform' => 'x', 'workspace' => $this->team->slug]));
});

it('gives a link that reconnects a channel named the way the user names it', function () {
    $response = $this->tool(CreateConnectLink::class, ['reconnect_channel' => '@ada', 'expires_in_minutes' => 60])
        ->assertOk()
        ->assertStructuredContentPath('platform', 'x')
        ->assertStructuredContentPath('reconnects.channel_id', $this->channel->id)
        ->assertStructuredContentPath('expires_at', '2026-11-18T03:00:00+00:00')
        ->assertStructuredContentPath('next', 'check_channel_health');

    parse_str((string) parse_url(($this->content)($response)['url'], PHP_URL_QUERY), $query);
    expect($query['channel'])->toBe($this->channel->id);

    $this->tool(CreateConnectLink::class, ['reconnect_channel' => '@ada', 'platform' => 'bluesky'])->assertHasErrors()->assertStructuredContentPath('code', 'validation_failed');
    $this->tool(CreateConnectLink::class, ['reconnect_channel' => '@nobody'])->assertHasErrors()->assertStructuredContentPath('code', 'channel_not_found');
});

it('refuses a connect link for a platform nobody could connect, and to who may not connect', function () {
    $this->tool(CreateConnectLink::class, [])->assertHasErrors()->assertStructuredContentPath('code', 'validation_failed');
    $this->tool(CreateConnectLink::class, ['platform' => 'myspace'])->assertHasErrors()->assertStructuredContentPath('code', 'validation_failed');
    $this->tool(CreateConnectLink::class, ['platform' => 'x', 'expires_in_minutes' => 1])->assertHasErrors()->assertStructuredContentPath('code', 'validation_failed');

    // Known, but switched off.
    $this->tool(CreateConnectLink::class, ['platform' => 'linkedin'])
        ->assertHasErrors()
        ->assertStructuredContentPath('code', 'connector_disabled')
        ->assertStructuredContentPath('platform', 'linkedin');

    // The scope and the role.
    $this->actingThroughMcp($this->user, $this->team, [Scopes::CHANNELS_READ]);
    $this->tool(CreateConnectLink::class, ['platform' => 'x'])->assertHasErrors()->assertStructuredContentPath('code', 'insufficient_scope')->assertStructuredContentPath('required_scope', 'channels:write');

    ($this->as)(TeamRole::Editor);
    $this->tool(CreateConnectLink::class, ['platform' => 'x'])->assertHasErrors()->assertStructuredContentPath('code', 'role_forbidden');

    // The plan: no room for another channel, then the platform left out.
    $this->actingThroughMcp($this->user, $this->team);
    ($this->everything)(with: [Limit::Channels->value => 1]);

    $this->tool(CreateConnectLink::class, ['platform' => 'x'])
        ->assertHasErrors()
        ->assertStructuredContentPath('code', 'plan_limit_reached')
        ->assertStructuredContentPath('limit', 'channels')
        ->assertStructuredContentPath('upgrade_url', $this->upgrade);
    $this->tool(CreateConnectLink::class, ['reconnect_channel' => $this->channel->id])->assertOk();

    ($this->everything)(with: [TeamEntitlements::CONNECTORS => ['bluesky']]);

    $this->tool(CreateConnectLink::class, ['platform' => 'x'])
        ->assertHasErrors()
        ->assertStructuredContentPath('code', 'connector_not_in_plan')
        ->assertStructuredContentPath('upgrade_url', $this->upgrade);
});

/*
| create_media_upload_link, get_media_upload_link
*/
it('gives a hosted upload link and reports the files that arrived through it', function () {
    $created = ($this->content)($this->tool(CreateMediaUploadLink::class, ['max_files' => 2])
        ->assertOk()
        ->assertStructuredContentPath('workspace', $this->team->name)
        ->assertStructuredContentPath('requires_sign_in', false)
        ->assertStructuredContentPath('max_files', 2)
        ->assertStructuredContentPath('expires_at', '2026-11-18T02:30:00+00:00')
        ->assertStructuredContentPath('local_time', '2026-11-18T10:30:00+08:00')
        ->assertStructuredContentPath('next', 'get_media_upload_link'));

    $link = UploadLink::query()->sole();
    parse_str((string) parse_url($created['url'], PHP_URL_QUERY), $query);

    expect($created['upload_link_id'])->toBe($link->id)
        ->and(parse_url($created['url'], PHP_URL_PATH))->toStartWith('/u/upl_')
        ->and($link->token_hash)->toBe(hash('sha256', $query['t']))
        ->and($link->created_via)->toBe('mcp')
        ->and($link->api_key_id)->toBeNull()
        ->and($link->created_by)->toBe($this->user->id);

    $this->tool(GetMediaUploadLink::class, ['upload_link_id' => $link->id])
        ->assertOk()
        ->assertSee('No file has arrived yet')
        ->assertStructuredContentPath('status', 'pending')
        ->assertStructuredContentPath('files', [])
        ->assertStructuredContentMissingPath('url');

    // The user, signed in to nothing, drops a file on the page.
    Auth::forgetGuards();
    $bytes = $this->jpeg(640, 480);
    $path = parse_url($created['url'], PHP_URL_PATH);
    $headers = [UploadLinkController::TOKEN_HEADER => $query['t']];

    $session = $this->json('POST', "{$path}/files", ['filename' => 'From my desktop.jpg', 'content_type' => 'image/jpeg', 'size_bytes' => strlen($bytes)], $headers)->assertCreated();
    $this->json('POST', "{$path}/files/{$session->json('id')}/complete", ['parts' => $this->putParts($session, $bytes)], $headers)->assertOk()->assertJsonPath('status', 'ready');
    $this->json('POST', "{$path}/done", [], $headers)->assertOk();

    $media = Media::query()->sole();
    expect($media->uploaded_by)->toBe($this->user->id)->and($media->team_id)->toBe($this->team->id);

    $this->tool(GetMediaUploadLink::class, ['upload_link_id' => $link->id])
        ->assertOk()
        ->assertSee('1 file(s) arrived, 1 ready to use.')
        ->assertStructuredContentPath('status', 'completed')
        ->assertStructuredContentPath('files.0.id', $media->id)
        ->assertStructuredContentPath('files.0.status', 'ready')
        ->assertStructuredContentPath('files.0.filename', 'From my desktop.jpg');
});

it('keeps upload links behind the media scopes, a role that uploads, the workspace and the plan', function () {
    $link = ($this->content)($this->tool(CreateMediaUploadLink::class)->assertOk());
    $get = ['upload_link_id' => $link['upload_link_id']];

    $this->tool(CreateMediaUploadLink::class, ['max_files' => 50])->assertHasErrors()->assertStructuredContentPath('code', 'validation_failed');
    $this->tool(GetMediaUploadLink::class, ['upload_link_id' => 'not-an-id'])->assertHasErrors()->assertStructuredContentPath('code', 'not_found');

    ($this->as)(TeamRole::Viewer);
    $this->tool(CreateMediaUploadLink::class)->assertHasErrors()->assertStructuredContentPath('code', 'role_forbidden');

    $this->actingThroughMcp($this->user, $this->team, [Scopes::MEDIA_READ]);
    $this->tool(CreateMediaUploadLink::class)->assertHasErrors()->assertStructuredContentPath('code', 'insufficient_scope');
    $this->tool(GetMediaUploadLink::class, $get)->assertOk();

    $this->actingThroughMcp($this->user, $this->team, [Scopes::MEDIA_WRITE]);
    $this->tool(GetMediaUploadLink::class, $get)->assertHasErrors()->assertStructuredContentPath('code', 'insufficient_scope')->assertStructuredContentPath('required_scope', 'media:read');

    // Another workspace's agent does not see the link.
    [$stranger, $other] = $this->mcpWorkspace();
    $this->actingThroughMcp($stranger, $other);
    $this->tool(GetMediaUploadLink::class, $get)->assertHasErrors()->assertStructuredContentPath('code', 'not_found');

    // When the plan loses MCP, the page takes nothing more.
    ($this->everything)([Feature::Mcp->value]);
    parse_str((string) parse_url($link['url'], PHP_URL_QUERY), $query);
    Auth::forgetGuards();

    $this->json('POST', parse_url($link['url'], PHP_URL_PATH).'/files', ['filename' => 'a.jpg', 'content_type' => 'image/jpeg', 'size_bytes' => 100], [UploadLinkController::TOKEN_HEADER => $query['t']])
        ->assertStatus(410)->assertJsonPath('code', 'upload_link_revoked');

    expect(UploadLink::query()->count())->toBe(1)->and(Media::query()->count())->toBe(0);
});

/*
| update_thread
*/
it('marks a conversation done, assigns it and snoozes it', function () {
    $thread = InboxThread::factory()->on($this->facebookPage($this->team))->create();
    $editor = $this->member($this->team, TeamRole::Editor);
    $this->actingThroughMcp($this->user, $this->team);

    $this->tool(UpdateThread::class, ['thread_id' => $thread->id, 'assignee' => 'me'])
        ->assertOk()
        ->assertSee('assigned to '.$this->user->name)
        ->assertStructuredContentPath('assignee.id', $this->user->id)
        ->assertStructuredContentPath('status', 'open');

    $this->tool(UpdateThread::class, ['thread_id' => $thread->id, 'assignee' => (string) $editor->id])->assertOk()->assertStructuredContentPath('assignee.id', $editor->id);
    $this->tool(UpdateThread::class, ['thread_id' => $thread->id, 'assignee' => 'none'])->assertOk()->assertStructuredContentPath('assignee', null);

    // Snoozed until tomorrow 09:00 in Kuala Lumpur: out of the open list, in the snoozed one.
    $this->tool(UpdateThread::class, ['thread_id' => $thread->id, 'snoozed_until' => '2026-11-19T09:00:00+08:00'])
        ->assertOk()
        ->assertSee('snoozed until')
        ->assertStructuredContentPath('status', 'open')
        ->assertStructuredContentPath('snoozed_until', '2026-11-19T01:00:00+00:00');

    $this->tool(ListThreads::class)->assertOk()->assertStructuredContentCount(0, 'data');
    $this->tool(ListThreads::class, ['status' => 'snoozed'])->assertOk()->assertStructuredContentPath('data.0.id', $thread->id)->assertStructuredContentPath('data.0.snoozed_until', '2026-11-19T01:00:00+00:00');

    $this->tool(UpdateThread::class, ['thread_id' => $thread->id, 'end_snooze' => true])->assertOk()->assertStructuredContentPath('snoozed_until', null);

    $this->tool(UpdateThread::class, ['thread_id' => $thread->id, 'status' => 'done'])->assertOk()->assertSee('done')->assertStructuredContentPath('status', 'done');
    expect($thread->fresh()->status)->toBe(ThreadStatus::Done);

    // What cannot be: nothing to change, a time without an offset, snoozing what is done.
    $this->tool(UpdateThread::class, ['thread_id' => $thread->id])->assertHasErrors()->assertStructuredContentPath('code', 'validation_failed');
    $this->tool(UpdateThread::class, ['thread_id' => $thread->id, 'assignee' => 'somebody'])->assertHasErrors()->assertStructuredContentPath('code', 'validation_failed');
    $this->tool(UpdateThread::class, ['thread_id' => $thread->id, 'snoozed_until' => 'tomorrow at nine'])->assertHasErrors()->assertStructuredContentPath('code', 'validation_failed');
    $this->tool(UpdateThread::class, ['thread_id' => $thread->id, 'snoozed_until' => '2026-11-19T09:00:00+08:00'])->assertHasErrors()->assertStructuredContentPath('code', 'invalid_state');
    $this->tool(UpdateThread::class, ['thread_id' => $thread->id, 'assignee' => '999999'])->assertHasErrors()->assertStructuredContentPath('code', 'unknown_reference');
});

it('keeps update_thread behind the scope, the role, the workspace and the plan', function () {
    $thread = InboxThread::factory()->on($this->facebookPage($this->team))->create(['assignee_id' => $this->user->id]);
    $done = ['thread_id' => $thread->id, 'status' => 'done'];

    $this->actingThroughMcp($this->user, $this->team, [Scopes::INBOX_READ]);
    $this->tool(UpdateThread::class, $done)->assertHasErrors()->assertStructuredContentPath('code', 'insufficient_scope')->assertStructuredContentPath('required_scope', 'inbox:write');

    // A contributor changes their own conversations only; a viewer none.
    ($this->as)(TeamRole::Contributor);
    $this->tool(UpdateThread::class, $done)->assertHasErrors()->assertStructuredContentPath('code', 'role_forbidden');

    ($this->as)(TeamRole::Viewer);
    $this->tool(UpdateThread::class, $done)->assertHasErrors()->assertStructuredContentPath('code', 'role_forbidden');

    [$stranger, $other] = $this->workspace();
    $this->planFor($other, [Feature::Mcp->value => true, Feature::Inbox->value => true, Limit::ApiCallsMonthly->value => null]);
    $this->actingThroughMcp($stranger, $other);
    $this->tool(UpdateThread::class, $done)->assertHasErrors()->assertStructuredContentPath('code', 'not_found');

    ($this->everything)([Feature::Inbox->value]);
    $this->actingThroughMcp($this->user, $this->team);
    $this->tool(UpdateThread::class, $done)
        ->assertHasErrors()
        ->assertStructuredContentPath('code', 'feature_not_in_plan')
        ->assertStructuredContentPath('upgrade_url', $this->upgrade);

    expect($thread->fresh()->status)->toBe(ThreadStatus::Open);
});

/*
| get_best_times
*/
it('says when the workspace\'s posts did best, and says so when there is too little to go on', function () {
    $channel = $this->insightsChannel($this->team, 'bluesky', ['external_id' => 'did:plc:1', 'name' => 'Ada on Bluesky']);

    $this->tool(GetBestTimes::class)
        ->assertOk()
        ->assertSee('Not enough posts')
        ->assertStructuredContentPath('timezone', 'Asia/Kuala_Lumpur')
        ->assertStructuredContentPath('metric', 'engagement')
        ->assertStructuredContentPath('enough', false)
        ->assertStructuredContentPath('sample_size', 0)
        ->assertStructuredContentPath('data', []);

    // Ten posts on Mondays at 09:00 local time that did well, ten on Tuesdays at 20:00 that did not.
    foreach (range(1, 10) as $week) {
        $monday = CarbonImmutable::parse('2026-11-16 01:00:00', 'UTC')->subWeeks($week);
        $this->latestMetrics($this->publishedTarget($channel, "m{$week}", $monday, 'Morning'), ['impressions' => 1000, 'engagement' => 100]);
        $this->latestMetrics($this->publishedTarget($channel, "t{$week}", $monday->addDay()->addHours(11), 'Evening'), ['impressions' => 1000, 'engagement' => 10]);
    }

    $report = ($this->content)($this->tool(GetBestTimes::class, ['channel' => 'bluesky'])
        ->assertOk()
        ->assertSee('best hour(s), measured on 20 post(s).')
        ->assertStructuredContentPath('channel.channel_id', $channel->id)
        ->assertStructuredContentPath('sample_size', 20)
        ->assertStructuredContentPath('enough', true)
        ->assertStructuredContentPath('reason', null));

    expect($report['data'][0])->toMatchArray(['weekday' => 1, 'weekday_name' => 'Monday', 'hour' => 9, 'posts' => 10])
        ->and($report['data'][0]['score'])->toBeGreaterThan(1);
});

it('keeps get_best_times behind the scope, the role and the plan', function () {
    $this->actingThroughMcp($this->user, $this->team, [Scopes::POSTS_READ]);
    $this->tool(GetBestTimes::class)->assertHasErrors()->assertStructuredContentPath('code', 'insufficient_scope')->assertStructuredContentPath('required_scope', 'insights:read');

    $this->actingThroughMcp($this->user, $this->team);
    $this->tool(GetBestTimes::class, ['channel' => '@nobody'])->assertHasErrors()->assertStructuredContentPath('code', 'channel_not_found');

    ($this->everything)([Feature::Insights->value]);
    $this->tool(GetBestTimes::class)
        ->assertHasErrors()
        ->assertStructuredContentPath('code', 'feature_not_in_plan')
        ->assertStructuredContentPath('feature', 'insights')
        ->assertStructuredContentPath('upgrade_url', $this->upgrade);
});

/*
| sync_inbox
*/
it('asks the platforms for the inbox now, once every 30 seconds, for every channel or one', function () {
    Queue::fake();
    $page = $this->facebookPage($this->team);

    [, $other] = $this->workspace();
    $this->planFor($other, [Feature::Inbox->value => true, TeamEntitlements::CONNECTORS => '*']);
    $this->facebookPage($other, ['external_id' => '999']);
    app(Entitlements::class)->flush();

    $this->tool(SyncInbox::class)
        ->assertOk()
        ->assertSee('2 pull(s) queued')
        ->assertStructuredContentPath('queued', 2)
        ->assertStructuredContentPath('channel_id', null);

    Queue::assertPushed(SyncInboxJob::class, 2);
    Queue::assertPushed(fn (SyncInboxJob $job) => $job->channelId === $page->id);

    $this->tool(SyncInbox::class)
        ->assertHasErrors()
        ->assertStructuredContentPath('code', 'rate_limited')
        ->assertStructuredContentPath('retry_after', 30);

    $this->travel(31)->seconds();

    $this->tool(SyncInbox::class, ['channel' => $page->id])
        ->assertOk()
        ->assertStructuredContentPath('queued', 2)
        ->assertStructuredContentPath('channel_id', $page->id);
});

it('keeps sync_inbox behind the scope, the plan and the workspace', function () {
    Queue::fake();
    $this->facebookPage($this->team);

    $this->actingThroughMcp($this->user, $this->team, [Scopes::POSTS_READ]);
    $this->tool(SyncInbox::class)->assertHasErrors()->assertStructuredContentPath('code', 'insufficient_scope')->assertStructuredContentPath('required_scope', 'inbox:read');

    [$stranger, $other] = $this->workspace();
    $this->planFor($other, [Feature::Mcp->value => true, Feature::Inbox->value => true, Limit::ApiCallsMonthly->value => null]);
    $this->actingThroughMcp($stranger, $other);
    $this->tool(SyncInbox::class, ['channel' => $this->channel->id])->assertHasErrors()->assertStructuredContentPath('code', 'channel_not_found');

    ($this->everything)([Feature::Inbox->value]);
    $this->actingThroughMcp($this->user, $this->team);
    $this->tool(SyncInbox::class)->assertHasErrors()->assertStructuredContentPath('code', 'feature_not_in_plan');

    Queue::assertNothingPushed();
});
