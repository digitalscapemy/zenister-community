<?php

use App\Api\ApiScope;
use App\Api\PublicId;
use App\Entitlements\Entitlements;
use App\Entitlements\Limit;
use App\Enums\TeamRole;
use App\Flows\FlowStatus;
use App\Models\Flow;
use App\Models\FlowRun;
use App\Models\Source;
use App\Support\SafeHttp;
use Carbon\CarbonImmutable;
use Tests\Feature\Api\Support\UsesApi;
use Tests\Feature\Flows\Support\BuildsFlows;
use Tests\Feature\Insights\SeedsInsights;

uses(UsesApi::class, SeedsInsights::class, BuildsFlows::class);

/*
| Insights (docs/API.md 4.11), flows (4.12) and feeds (4.13) through the
| public API.
*/

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2026-11-24 04:00:00', 'UTC'));
    $this->fakeDns();

    [$this->user, $this->team] = $this->workspace();
    $this->team->forceFill(['timezone' => 'Asia/Kuala_Lumpur'])->save();
    $this->insightsPlan($this->team);
    $this->allowApi($this->team);
    $this->team->forceFill(['limit_overrides' => [...$this->team->limit_overrides, Limit::ActiveFlows->value => ['value' => 5]]])->save();
    app(Entitlements::class)->flush();

    $this->key = $this->apiKey($this->user, $this->team);
    $this->test = $this->apiKey($this->user, $this->team, live: false);

    $this->seed = function () {
        $channel = $this->insightsChannel($this->team, 'x', ['external_id' => '42', 'name' => 'Ada']);

        $this->channelDay($channel, '2026-11-22', ['impressions' => 400, 'engagement' => 30, 'followers' => 990]);
        $this->channelDay($channel, '2026-11-23', ['impressions' => 600, 'engagement' => 50, 'followers' => 1000]);
        $this->channelDay($channel, '2026-10-20', ['impressions' => 500, 'engagement' => 20, 'followers' => 900]);

        $first = $this->publishedTarget($channel, '1', '2026-11-22 03:00:00', 'Launch day');
        $second = $this->publishedTarget($channel, '2', '2026-11-23 03:00:00', 'Second post');
        // Made with a test key: never counted.
        $this->publishedTarget($channel, '3', '2026-11-23 05:00:00', 'A test post', livemode: false);

        $this->latestMetrics($first, ['impressions' => 700, 'engagement' => 60]);
        $this->latestMetrics($second, ['impressions' => 300, 'engagement' => 20]);

        return [$channel, $first, $second];
    };

    $this->flowBody = fn (array $extra = []) => [
        'name' => 'Tell me when a post fails',
        'trigger' => ['type' => 'post_failed', 'config' => ['channel_ids' => []]],
        'actions' => [['type' => 'send_webhook', 'config' => ['url' => 'https://hooks.example.com/failed']]],
        ...$extra,
    ];
});

/*
| Insights
*/
it('reads the overview, per channel, and for one channel', function () {
    [$channel] = ($this->seed)();
    $ch = $this->chId($channel->id);

    $this->api($this->key, 'GET', 'insights/overview')
        ->assertOk()
        ->assertJsonPath('from', '2026-10-26')
        ->assertJsonPath('to', '2026-11-24')
        ->assertJsonPath('days', 30)
        ->assertJsonPath('timezone', 'Asia/Kuala_Lumpur')
        ->assertJsonPath('totals.impressions', 1000)
        ->assertJsonPath('totals.engagement', 80)
        ->assertJsonPath('totals.followers', 1000)
        // Not reported by the platform: null, never zero.
        ->assertJsonPath('totals.clicks', null)
        ->assertJsonPath('previous.impressions', 500)
        ->assertJsonPath('posts_published', 2)
        ->assertJsonCount(30, 'daily');

    $this->api($this->key, 'GET', 'insights/overview?from=2026-11-23&to=2026-11-23&channel_id='.$ch)
        ->assertOk()->assertJsonPath('days', 1)->assertJsonPath('totals.impressions', 600)->assertJsonPath('posts_published', 1);

    $this->api($this->key, 'GET', 'insights/channels?range=7d')
        ->assertOk()
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.channel_id', $ch)
        ->assertJsonPath('data.0.name', 'Ada')
        ->assertJsonPath('data.0.totals.impressions', 1000)
        ->assertJsonPath('data.0.posts_published', 2);

    $this->api($this->key, 'GET', "insights/channels/{$ch}")
        ->assertOk()->assertJsonPath('channel_id', $ch)->assertJsonPath('platform', 'x')->assertJsonPath('totals.engagement', 80);

    $this->api($this->key, 'GET', 'insights/channels/ch_nope')->assertNotFound();
    $this->api($this->key, 'GET', 'insights/overview?channel_id=ch_nope')->assertNotFound()->assertJsonPath('code', 'resource_not_found');
});

it('lists published posts with their numbers, sorted and paged', function () {
    [$channel, $first, $second] = ($this->seed)();

    $page = $this->api($this->key, 'GET', 'insights/posts?limit=1')
        ->assertOk()
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.post_target_id', $this->targetId($second->id))
        ->assertJsonPath('data.0.post_id', $this->postId($second->post_id))
        ->assertJsonPath('data.0.channel_id', $this->chId($channel->id))
        ->assertJsonPath('data.0.text_preview', 'Second post')
        ->assertJsonPath('data.0.published_at', '2026-11-23T03:00:00Z')
        ->assertJsonPath('data.0.metrics.impressions', 300)
        ->assertJsonPath('data.0.metrics.clicks', null);

    // Two posts, not three: the one made with a test key is left out.
    $this->api($this->key, 'GET', 'insights/posts?limit=1&cursor='.urlencode($page->json('next_cursor')))
        ->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.post_target_id', $this->targetId($first->id))->assertJsonPath('next_cursor', null);

    $this->api($this->key, 'GET', 'insights/posts?sort=-impressions')->assertOk()->assertJsonPath('data.0.post_target_id', $this->targetId($first->id));
    $this->api($this->key, 'GET', 'insights/posts?q=launch')->assertOk()->assertJsonCount(1, 'data');
    $this->api($this->key, 'GET', 'insights/posts?sort=impressions')->assertUnprocessable()->assertJsonPath('errors.0.field', 'sort');
});

it('says when there are too few posts for best times, and exports CSV', function () {
    ($this->seed)();

    $this->api($this->key, 'GET', 'insights/best_times')
        ->assertOk()
        ->assertJsonPath('timezone', 'Asia/Kuala_Lumpur')
        ->assertJsonPath('metric', 'engagement')
        ->assertJsonPath('enough', false)
        ->assertJsonStructure(['from', 'to', 'sample_size', 'reason', 'data']);

    $response = $this->api($this->key, 'GET', 'insights/export?report=posts')->assertOk();

    expect($response->headers->get('Content-Type'))->toStartWith('text/csv')
        ->and($response->headers->get('Content-Disposition'))->toContain('zenister-insights-posts-2026-10-26-to-2026-11-24.csv')
        ->and($response->streamedContent())->toContain('Second post')->not->toContain('A test post');

    $this->api($this->key, 'GET', 'insights/export')->assertUnprocessable()->assertJsonPath('errors.0.field', 'report');
});

it('refuses a period that is malformed, backwards, too long or before the plan\'s history', function () {
    $this->api($this->key, 'GET', 'insights/overview?from=2026-11-01')->assertUnprocessable()->assertJsonPath('code', 'validation_failed');
    $this->api($this->key, 'GET', 'insights/overview?from=2026-11-01T00:00:00Z&to=2026-11-02')->assertUnprocessable()->assertJsonPath('errors.0.field', 'from');
    $this->api($this->key, 'GET', 'insights/overview?from=2026-11-10&to=2026-11-01')->assertUnprocessable()->assertJsonPath('errors.0.field', 'to');
    $this->api($this->key, 'GET', 'insights/overview?range=7d&from=2026-11-01&to=2026-11-02')->assertUnprocessable()->assertJsonPath('errors.0.code', 'mutually_exclusive');
    $this->api($this->key, 'GET', 'insights/overview?range=forever')->assertUnprocessable()->assertJsonPath('errors.0.field', 'range');
    $this->api($this->key, 'GET', 'insights/overview?from=2024-01-01&to=2026-11-01')->assertUnprocessable()->assertJsonPath('errors.0.field', 'from');

    // The heavy bucket is 6 a second on this tier; let the second pass.
    $this->travel(1)->seconds();

    // A plan that shows 30 days back.
    $this->insightsPlan($this->team, true, 30);
    $this->allowApi($this->team);

    $this->api($this->key, 'GET', 'insights/overview?range=90d')->assertStatus(402)->assertJsonStructure(['code', 'upgrade_url']);
    $this->api($this->key, 'GET', 'insights/overview?range=30d')->assertOk();
});

it('keeps insights behind the plan, the scope and the role', function () {
    ($this->seed)();

    $this->api($this->apiKey($this->user, $this->team, [ApiScope::PostsRead]), 'GET', 'insights/overview')
        ->assertForbidden()->assertJsonPath('code', 'insufficient_scope')->assertJsonPath('required_scope', 'insights:read');

    // A viewer reads insights but may not export them.
    $viewer = $this->apiKey($this->member($this->team, TeamRole::Viewer), $this->team);
    $this->api($viewer, 'GET', 'insights/overview')->assertOk();
    $this->api($viewer, 'GET', 'insights/export?report=overview')->assertForbidden()->assertJsonPath('code', 'role_forbidden')->assertJsonPath('required_role', 'editor');

    // A test key reads the real numbers; there is nothing to change here.
    $this->api($this->test, 'GET', 'insights/overview')->assertOk()->assertJsonPath('posts_published', 2);

    [$stranger, $other] = $this->apiWorkspace();
    $this->insightsPlan($other);
    $this->allowApi($other);
    $this->api($this->apiKey($stranger, $other), 'GET', 'insights/overview')->assertOk()->assertJsonPath('posts_published', 0)->assertJsonPath('totals.impressions', null);

    $this->insightsPlan($this->team, false);
    $this->allowApi($this->team);

    foreach (['insights/overview', 'insights/channels', 'insights/posts', 'insights/best_times', 'insights/export?report=overview'] as $path) {
        $this->api($this->key, 'GET', $path)->assertStatus(402)->assertJsonPath('code', 'feature_not_in_plan')->assertJsonPath('feature', 'insights');
    }
});

it('counts insights against the heavy bucket', function () {
    config(['api.rate_limits.heavy' => 2]);

    $this->api($this->key, 'GET', 'insights/overview')->assertOk()->assertHeader('RateLimit-Limit', '2');
    $this->api($this->key, 'GET', 'insights/channels')->assertOk();
    $this->api($this->key, 'GET', 'insights/posts')->assertStatus(429)->assertJsonPath('code', 'rate_limited')->assertJsonPath('bucket', 'heavy');

    // Other endpoints are not held back by it.
    $this->api($this->key, 'GET', 'workspace')->assertOk();
});

/*
| Flows
*/
it('creates, reads, changes, switches and deletes a flow', function () {
    $this->fakePlatform();
    $channel = $this->fakeChannel($this->team, ['name' => 'Ada on X']);
    $ch = $this->chId($channel->id);

    $id = $this->api($this->key, 'POST', 'flows', ($this->flowBody)(['trigger' => ['type' => 'post_failed', 'config' => ['channel_ids' => [$ch]]]]))
        ->assertCreated()
        ->assertJsonPath('name', 'Tell me when a post fails')
        ->assertJsonPath('enabled', false)
        ->assertJsonPath('status', 'paused')
        ->assertJsonPath('trigger.type', 'post_failed')
        // IDs inside a flow are public IDs on the way out, record IDs in the database.
        ->assertJsonPath('trigger.config.channel_ids', [$ch])
        ->assertJsonPath('actions.0.type', 'send_webhook')
        ->assertJsonPath('actions.0.config.url', 'https://hooks.example.com/failed')
        ->assertJsonMissingPath('signing_secret')
        ->json('id');

    $flow = Flow::query()->sole();

    expect($this->uuid(PublicId::FLOW, $id))->toBe($flow->id)
        ->and($flow->trigger_config['channel_ids'])->toBe([$channel->id]);

    $this->api($this->key, 'GET', "flows/{$id}")->assertOk()->assertJsonPath('id', $id);
    $this->api($this->key, 'GET', 'flows')->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('next_cursor', null);
    $this->api($this->key, 'GET', 'flows?enabled=true')->assertOk()->assertJsonCount(0, 'data');
    $this->api($this->key, 'GET', 'flows?trigger_type=post_failed')->assertOk()->assertJsonCount(1, 'data');

    // Only the name is sent: the trigger and the actions stay.
    $this->api($this->key, 'PATCH', "flows/{$id}", ['name' => 'Renamed'])
        ->assertOk()->assertJsonPath('name', 'Renamed')->assertJsonPath('trigger.config.channel_ids', [$ch])->assertJsonPath('actions.0.type', 'send_webhook');

    $this->api($this->key, 'PATCH', "flows/{$id}", ['enabled' => true])->assertUnprocessable()->assertJsonPath('errors.0.code', 'unknown_field');

    $this->api($this->key, 'POST', "flows/{$id}/enable")->assertOk()->assertJsonPath('enabled', true)->assertJsonPath('status', 'active');
    $this->api($this->key, 'POST', "flows/{$id}/enable")->assertOk()->assertJsonPath('enabled', true);
    $this->api($this->key, 'POST', "flows/{$id}/disable")->assertOk()->assertJsonPath('enabled', false);

    FlowRun::query()->forceCreate([
        'team_id' => $this->team->id, 'flow_id' => $flow->id, 'flow_version' => 1, 'trigger_key' => 'post-1', 'status' => 'succeeded',
        'context' => ['type' => 'post_failed', 'summary' => 'A post failed'],
        'actions' => $flow->actions, 'steps' => [['status' => 'succeeded', 'output' => ['status' => 200]]],
        'started_at' => now(), 'finished_at' => now(),
    ]);

    $this->api($this->key, 'GET', "flows/{$id}/runs")
        ->assertOk()
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.flow_id', $id)
        ->assertJsonPath('data.0.status', 'succeeded')
        ->assertJsonPath('data.0.trigger.summary', 'A post failed')
        ->assertJsonPath('data.0.steps.0.type', 'send_webhook')
        ->assertJsonPath('data.0.steps.0.status', 'succeeded');

    $this->api($this->key, 'GET', "flows/{$id}/runs?status=failed")->assertOk()->assertJsonCount(0, 'data');
    $this->api($this->key, 'GET', "flows/{$id}/runs?status=exploded")->assertUnprocessable();

    $this->api($this->key, 'DELETE', "flows/{$id}")->assertNoContent();
    $this->api($this->key, 'GET', "flows/{$id}")->assertNotFound();
});

afterEach(fn () => SafeHttp::resolveUsing(null));

it('refuses a flow its rules do not accept, with the field', function () {
    $this->api($this->key, 'POST', 'flows', ['name' => 'Empty'])->assertUnprocessable()->assertJsonPath('code', 'validation_failed');

    $this->api($this->key, 'POST', 'flows', ($this->flowBody)(['trigger' => ['type' => 'the_moon_is_full']]))
        ->assertUnprocessable()->assertJsonPath('errors.0.field', 'trigger.type');

    $this->api($this->key, 'POST', 'flows', ($this->flowBody)(['trigger' => ['type' => 'source_item_found', 'config' => ['source_id' => 'src_nope']]]))
        ->assertUnprocessable()->assertJsonPath('errors.0.field', 'trigger.source_id');

    $this->api($this->key, 'POST', 'flows', ($this->flowBody)(['colour' => 'red']))->assertUnprocessable()->assertJsonPath('errors.0.code', 'unknown_field');

    expect(Flow::query()->count())->toBe(0);
});

it('creates nothing when a flow cannot be switched on within the plan', function () {
    $this->team->forceFill(['limit_overrides' => [...$this->team->limit_overrides, Limit::ActiveFlows->value => ['value' => 1]]])->save();
    app(Entitlements::class)->flush();

    $this->api($this->key, 'POST', 'flows', ($this->flowBody)(['enabled' => true]))->assertCreated()->assertJsonPath('enabled', true);

    $this->api($this->key, 'POST', 'flows', ($this->flowBody)(['name' => 'One too many', 'enabled' => true]))
        ->assertStatus(402)->assertJsonPath('code', 'plan_limit_reached')->assertJsonPath('limit', 'active_flows');

    expect(Flow::query()->count())->toBe(1);

    // Switched off, it is welcome.
    $id = $this->api($this->key, 'POST', 'flows', ($this->flowBody)(['name' => 'For later']))->assertCreated()->json('id');
    $this->api($this->key, 'POST', "flows/{$id}/enable")->assertStatus(402)->assertJsonPath('code', 'plan_limit_reached');
});

it('follows a feed, lists it with the flows that use it, and removes it', function () {
    $source = $this->source($this->user, $this->team, [['guid' => 'old-1', 'title' => 'Old news']]);
    $src = PublicId::encode(PublicId::SOURCE, $source->id);

    $this->api($this->key, 'GET', 'sources')
        ->assertOk()
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.id', $src)
        ->assertJsonPath('data.0.type', $source->kind)
        ->assertJsonPath('data.0.status', 'active')
        ->assertJsonPath('data.0.used_by_flow_ids', []);

    $this->fakePlatform();
    $channel = $this->fakeChannel($this->team);

    $flowId = $this->api($this->key, 'POST', 'flows', [
        'name' => 'Blog to drafts',
        'trigger' => ['type' => 'source_item_found', 'config' => ['source_id' => $src]],
        'actions' => [['type' => 'create_post', 'config' => ['mode' => 'draft', 'channel_ids' => [$this->chId($channel->id)], 'text_template' => '{{item.title}}']]],
    ])->assertCreated()->assertJsonPath('trigger.config.source_id', $src)->assertJsonPath('actions.0.config.channel_ids', [$this->chId($channel->id)])->json('id');

    $this->api($this->key, 'GET', 'sources')->assertJsonPath('data.0.used_by_flow_ids', [$flowId]);

    $this->api($this->key, 'DELETE', "sources/{$src}")->assertConflict()->assertJsonPath('code', 'resource_in_use')->assertJsonPath('used_by', [$flowId]);

    $this->api($this->key, 'DELETE', "flows/{$flowId}")->assertNoContent();
    $this->api($this->key, 'DELETE', "sources/{$src}")->assertNoContent();

    expect(Source::query()->count())->toBe(0);
});

it('keeps flows and feeds behind scope, role, workspace and live keys', function () {
    $id = $this->api($this->key, 'POST', 'flows', ($this->flowBody)())->assertCreated()->json('id');
    $flow = Flow::query()->sole();

    $this->api($this->apiKey($this->user, $this->team, [ApiScope::PostsRead]), 'GET', 'flows')->assertForbidden()->assertJsonPath('required_scope', 'flows:read');
    $this->api($this->apiKey($this->user, $this->team, [ApiScope::PostsRead]), 'GET', 'sources')->assertForbidden()->assertJsonPath('required_scope', 'flows:read');

    $read = $this->apiKey($this->user, $this->team, [ApiScope::FlowsRead]);
    $this->api($read, 'GET', "flows/{$id}/runs")->assertOk();

    // A contributor sees flows and manages none; a test key reads them and changes none.
    $contributor = $this->apiKey($this->member($this->team, TeamRole::Contributor), $this->team);
    $this->api($contributor, 'GET', "flows/{$id}")->assertOk();
    $this->api($this->test, 'GET', "flows/{$id}")->assertOk();

    foreach ([
        ['POST', 'flows', ($this->flowBody)()],
        ['PATCH', "flows/{$id}", ['name' => 'Taken over']],
        ['DELETE', "flows/{$id}", []],
        ['POST', "flows/{$id}/enable", []],
        ['POST', "flows/{$id}/disable", []],
        ['POST', 'sources', ['url' => 'https://blog.example.com/feed.xml']],
    ] as [$method, $path, $data]) {
        $this->api($read, $method, $path, $data)->assertForbidden()->assertJsonPath('code', 'insufficient_scope')->assertJsonPath('required_scope', 'flows:write');
        $this->api($contributor, $method, $path, $data)->assertForbidden()->assertJsonPath('code', 'role_forbidden')->assertJsonPath('required_role', 'editor');
        $this->api($this->test, $method, $path, $data)->assertForbidden()->assertJsonPath('code', 'live_key_required');
    }

    [$stranger, $other] = $this->apiWorkspace();
    $key = $this->apiKey($stranger, $other);

    $this->api($key, 'GET', 'flows')->assertOk()->assertJsonCount(0, 'data');
    $this->api($key, 'GET', "flows/{$id}")->assertNotFound();
    $this->api($key, 'PATCH', "flows/{$id}", ['name' => 'Taken over'])->assertNotFound();
    $this->api($key, 'POST', "flows/{$id}/enable")->assertNotFound();
    $this->api($key, 'DELETE', "flows/{$id}")->assertNotFound();

    expect($flow->fresh()->name)->toBe('Tell me when a post fails')
        ->and($flow->fresh()->status)->toBe(FlowStatus::Paused)
        ->and(Flow::query()->count())->toBe(1)
        ->and(Source::query()->count())->toBe(0);
});
