<?php

use App\Actions\Flows\PollSource;
use App\Audit\Audit;
use App\Audit\AuditActor;
use App\Audit\AuditVia;
use App\Filament\Resources\AuditLogs\AuditLogResource;
use App\Mcp\McpContext;
use App\Mcp\OAuth\Scopes;
use App\Mcp\Tools\SetQueueSlots;
use App\Models\ApiKey;
use App\Models\AuditLog;
use App\Support\SafeHttp;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Http;
use Tests\Feature\Api\Support\UsesApi;
use Tests\Feature\Flows\Support\BuildsFlows;
use Tests\Feature\Mcp\Support\UsesMcp;

uses(UsesApi::class, UsesMcp::class, BuildsFlows::class);

/*
| Audit entries tell an API key, a connected app (MCP client) and a flow
| apart from the member behind them (App\Audit\AuditVia): `actor_type` says
| which, `via_id` and `via_name` name it, `actor_id` stays the member.
*/

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2026-11-18 02:00:00', 'UTC'));
    Http::preventStrayRequests();
    SafeHttp::resolveUsing(fn (string $host) => ['93.184.216.34']);

    [$this->user, $this->team] = $this->apiWorkspace();
    $this->allowMcp($this->team);
    $this->allowApi($this->team);
    $this->commentingPlatform();
    $this->fakeMedia();
    $this->channel = $this->fakeChannel($this->team, ['name' => 'Ada on X', 'handle' => 'ada']);
});

it('attributes what an API key did to the key, and keeps the member it acts as', function () {
    $token = $this->apiKey($this->user, $this->team, name: 'Zapier');
    $key = ApiKey::query()->where('token_hash', ApiKey::hash($token))->sole();

    $this->api($token, 'POST', 'webhooks', ['url' => 'https://hooks.example.com/zenister', 'events' => ['post.published']])->assertCreated();

    $entry = auditEntry('webhook.created');

    expect($entry->actor_type)->toBe(AuditActor::ApiKey)
        ->and($entry->via_id)->toBe($key->id)
        ->and($entry->via_name)->toBe('Zapier')
        ->and($entry->actor_id)->toBe($this->user->id)
        ->and($entry->team_id)->toBe($this->team->id)
        ->and(AuditLogResource::actorLabel($entry))->toBe("Zapier (as {$this->user->email})");
});

it('still attributes what a member does in the app to the member', function () {
    $this->actingAs($this->user);

    Audit::record('workspace.updated', $this->team, team: $this->team);

    $entry = auditEntry('workspace.updated');

    expect($entry->actor_type)->toBe(AuditActor::User)
        ->and($entry->via_id)->toBeNull()
        ->and($entry->via_name)->toBeNull()
        ->and($entry->actor_id)->toBe($this->user->id);
});

it('attributes what a connected app did to the MCP client', function () {
    app()->instance(McpContext::class, new McpContext(
        $this->user,
        $this->team,
        Scopes::grantableIds(),
        '0193d6f0-0000-7000-8000-000000000001',
        'Claude',
    ));

    $this->tool(SetQueueSlots::class, ['channel' => $this->channel->id, 'slots' => [['weekday' => 1, 'time' => '09:00']]])
        ->assertOk();

    $entry = auditEntry('channel.queue_slots_updated');

    expect($entry->actor_type)->toBe(AuditActor::McpClient)
        ->and($entry->via_id)->toBe('0193d6f0-0000-7000-8000-000000000001')
        ->and($entry->via_name)->toBe('Claude')
        ->and($entry->actor_id)->toBe($this->user->id);
});

it('attributes what a flow did to the flow, with the member it acts as', function () {
    $this->fakeDns();
    $source = $this->source($this->user, $this->team);

    $flow = $this->flow($this->user, $this->team, ['type' => 'source_item_found', 'config' => ['source_id' => $source->id]], [[
        'type' => 'create_post',
        'config' => ['mode' => 'offset', 'offset_minutes' => 90, 'channel_ids' => [$this->channel->id], 'text_template' => '{{item.title}}'],
    ]], name: 'Blog to X');

    // Saving and switching the flow on was the member's own doing.
    expect(auditEntry('flow.created')->actor_type)->toBe(AuditActor::User);

    $this->travel(20)->minutes();
    $this->serveFeed([['guid' => 'n-1', 'title' => 'Fresh news']]);
    app(PollSource::class)->handle($source->fresh());

    $entry = auditEntry('post.scheduled');

    expect($entry)->not->toBeNull()
        ->and($entry->actor_type)->toBe(AuditActor::Flow)
        ->and($entry->via_id)->toBe($flow->id)
        ->and($entry->via_name)->toBe('Blog to X')
        ->and($entry->actor_id)->toBe($this->user->id);

    // Nothing of the flow is left behind once its step is over.
    expect(AuditVia::current())->toBeNull();
});

it('forgets the flow when its step throws, and lets a flow inside an API request win', function () {
    $flow = $this->flow($this->user, $this->team, ['type' => 'post_published', 'config' => []], [[
        'type' => 'notify',
        'config' => ['audience' => 'creator', 'channels' => ['in_app'], 'message' => 'Out'],
    ]], enable: false);

    try {
        AuditVia::flow($flow, $this->user, fn () => throw new RuntimeException('boom'));
    } catch (RuntimeException) {
        // Expected.
    }

    expect(AuditVia::current())->toBeNull();

    $inside = AuditVia::flow($flow, $this->user, fn () => Audit::system('flow.test_entry', $flow, team: $this->team));

    expect($inside->actor_type)->toBe(AuditActor::Flow)
        ->and($inside->via_id)->toBe($flow->id)
        ->and($inside->actor_id)->toBe($this->user->id);

    // Outside of it, the system is the system again.
    expect(Audit::system('flow.test_entry_after', $flow, team: $this->team)->actor_type)->toBe(AuditActor::System)
        ->and(AuditLog::query()->where('actor_type', AuditActor::Flow->value)->count())->toBe(1);
});

it('never attributes an /admin action to a key or a flow', function () {
    $flow = $this->flow($this->user, $this->team, ['type' => 'post_published', 'config' => []], [[
        'type' => 'notify',
        'config' => ['audience' => 'creator', 'channels' => ['in_app'], 'message' => 'Out'],
    ]], enable: false);

    $entry = AuditVia::flow($flow, $this->user, fn () => Audit::admin('admin.user.suspended', $this->user, by: superadmin()));

    expect($entry->actor_type)->toBe(AuditActor::Admin)
        ->and($entry->via_id)->toBeNull();
});
