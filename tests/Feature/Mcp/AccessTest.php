<?php

use App\Entitlements\Entitlements;
use App\Entitlements\Limit;
use App\Enums\TeamRole;
use App\Enums\UserStatus;
use App\Mcp\Tools\CreatePost;
use App\Mcp\Tools\DeletePost;
use App\Mcp\Tools\GetPost;
use App\Mcp\Tools\GetWorkspace;
use App\Mcp\Tools\ListChannels;
use App\Mcp\Tools\ListPosts;
use App\Mcp\Tools\PublishPost;
use App\Mcp\Tools\SchedulePost;
use App\Mcp\Tools\UpdatePost;
use App\Models\Post;
use Inertia\Testing\AssertableInertia as Assert;
use Laravel\Passport\Passport;
use Tests\Feature\Mcp\Support\UsesMcp;

uses(UsesMcp::class);

beforeEach(function () {
    $this->withoutVite();

    [$this->user, $this->team] = $this->mcpWorkspace();
    $this->fakePlatform();
    $this->fakeMedia();
    $this->channel = $this->fakeChannel($this->team, ['name' => 'Ada on X', 'handle' => '@ada']);
});

/*
| One token, one workspace
*/
it('shakes hands with a client and tells it how to work', function () {
    $token = $this->connect($this->user, $this->team)['access_token'];

    $this->rpc($token, 'initialize', [
        'protocolVersion' => '2025-06-18',
        'capabilities' => (object) [],
        'clientInfo' => ['name' => 'claude-ai', 'version' => '1.0'],
    ])->assertOk()
        ->assertJsonPath('result.protocolVersion', '2025-06-18')
        ->assertJsonPath('result.serverInfo.name', 'Zenister')
        ->assertJsonPath('result.serverInfo.icons.0.src', url('/favicon-96.png'))
        ->assertJsonPath('result.serverInfo.icons.2.sizes', ['1024x1024'])
        ->assertJsonPath('result.capabilities.tools.listChanged', false)
        ->assertJsonMissingPath('result.capabilities.prompts')
        ->assertJsonPath('result.instructions', fn ($text) => str_contains($text, 'ambiguous_channel') && str_contains($text, 'get_workspace'));

    // Only POST carries messages; there is no stream to listen on.
    $this->get('/mcp')->assertStatus(405);
});

it('lists every tool to a connected client', function () {
    $tokens = $this->connect($this->user, $this->team);

    $tools = collect($this->rpc($tokens['access_token'], 'tools/list')->assertOk()->json('result.tools'));
    $names = $tools->pluck('name');

    // What a client is told about each tool's effects.
    expect($tools->firstWhere('name', 'list_posts')['annotations']['readOnlyHint'] ?? null)->toBeTrue()
        ->and($tools->firstWhere('name', 'delete_post')['annotations']['destructiveHint'] ?? null)->toBeTrue()
        ->and($tools->firstWhere('name', 'publish_post')['annotations']['openWorldHint'] ?? null)->toBeTrue()
        ->and($tools->firstWhere('name', 'create_post')['inputSchema']['properties'])->toHaveKeys(['text', 'media_ids', 'channels', 'schedule', 'options_by_channel']);

    expect($names->all())->toBe([
        'get_workspace', 'list_channels', 'get_channel_options', 'check_channel_health', 'create_connect_link',
        'get_queue_slots', 'set_queue_slots', 'get_next_slots',
        'list_media', 'get_media', 'import_media_from_url', 'create_media_upload_link', 'get_media_upload_link',
        'validate_post', 'create_post', 'list_posts', 'get_post', 'update_post', 'schedule_post', 'queue_post',
        'reschedule_post', 'publish_post', 'unschedule_post', 'duplicate_post', 'delete_post', 'retry_post',
        'create_batch', 'get_batch', 'schedule_batch',
        'list_threads', 'get_thread_messages', 'sync_inbox', 'reply_to_thread', 'update_thread',
        'get_insights_overview', 'get_post_insights', 'get_best_times', 'list_post_history', 'analyze_post_history',
        'list_flows', 'get_flow_runs', 'set_flow_enabled',
    ]);
});

it('acts in the workspace the token was made for and in no other one the person is in', function () {
    // The same person owns a second workspace, with its own channel and post.
    [, $second] = $this->mcpWorkspace();
    $second->members()->attach($this->user, ['role' => TeamRole::Owner->value]);
    $elsewhere = $this->fakeChannel($second, ['name' => 'Second brand']);
    $hidden = $this->draft($this->user->fresh(), $second, [$elsewhere], 'Only in the second workspace');
    $mine = $this->draft($this->user, $this->team, [$this->channel], 'In the first workspace');

    $token = $this->connect($this->user, $this->team)['access_token'];

    $this->callTool($token, 'get_workspace')->assertJsonPath('result.structuredContent.name', $this->team->name);

    $this->callTool($token, 'list_posts')
        ->assertJsonCount(1, 'result.structuredContent.data')
        ->assertJsonPath('result.structuredContent.data.0.id', $mine->id);

    $this->callTool($token, 'list_channels')
        ->assertJsonCount(1, 'result.structuredContent.data')
        ->assertJsonPath('result.structuredContent.data.0.channel_id', $this->channel->id);

    $this->callTool($token, 'get_post', ['post_id' => $hidden->id])
        ->assertJsonPath('result.isError', true)
        ->assertJsonPath('result.structuredContent.code', 'not_found');

    $this->callTool($token, 'delete_post', ['post_id' => $hidden->id])->assertJsonPath('result.structuredContent.code', 'not_found');

    $this->callTool($token, 'create_post', ['text' => 'Hello', 'channels' => [$elsewhere->id]])
        ->assertJsonPath('result.structuredContent.code', 'channel_not_found');

    expect(Post::query()->where('team_id', $second->id)->count())->toBe(1)
        ->and(Post::query()->whereKey($hidden->id)->exists())->toBeTrue();

    // A token for the second workspace sees the other half.
    $this->callTool($this->connect($this->user->fresh(), $second)['access_token'], 'list_posts')
        ->assertJsonCount(1, 'result.structuredContent.data')
        ->assertJsonPath('result.structuredContent.data.0.id', $hidden->id);
});

it('cannot reach another workspace\'s posts, channels or media', function () {
    [$stranger, $theirs] = $this->mcpWorkspace();
    $theirChannel = $this->fakeChannel($theirs, ['name' => 'Their brand']);
    $theirPost = $this->draft($stranger, $theirs, [$theirChannel], 'Not yours');
    $theirFile = $this->media->add($theirs);

    $this->actingThroughMcp($this->user, $this->team);

    foreach ([GetPost::class, UpdatePost::class, PublishPost::class, DeletePost::class] as $tool) {
        $this->tool($tool, ['post_id' => $theirPost->id, 'text' => 'Mine now'])
            ->assertHasErrors()
            ->assertStructuredContentPath('code', 'not_found');
    }

    $this->tool(ListPosts::class)->assertOk()->assertStructuredContentCount(0, 'data');
    $this->tool(ListChannels::class)->assertOk()->assertStructuredContentPath('data.0.channel_id', $this->channel->id)->assertStructuredContentCount(1, 'data');

    // A file of another workspace cannot be attached to a post here.
    $this->tool(CreatePost::class, ['text' => 'With their file', 'media_ids' => [$theirFile], 'channels' => [$this->channel->id]])
        ->assertHasErrors()
        ->assertStructuredContentPath('code', 'validation_failed');

    expect($theirPost->fresh()->body)->toBe('Not yours')
        ->and(Post::query()->where('team_id', $this->team->id)->count())->toBe(0);
});

it('stops working the moment the person leaves the workspace', function () {
    $member = $this->member($this->team, TeamRole::Editor);
    $token = $this->connect($member, $this->team)['access_token'];

    $this->callTool($token, 'get_workspace')->assertOk()->assertJsonPath('result.structuredContent.user.role', 'editor');

    $this->team->members()->detach($member);

    $this->callTool($token, 'get_workspace')->assertUnauthorized();
});

it('refuses a suspended account', function () {
    $token = $this->connect($this->user, $this->team)['access_token'];

    $this->user->forceFill(['status' => UserStatus::Suspended])->save();

    $this->callTool($token, 'get_workspace')->assertUnauthorized();
});

/*
| Scopes
*/
it('only does what the person allowed at consent', function () {
    $token = $this->connect($this->user, $this->team, ['workspace:read', 'posts:read'])['access_token'];

    $this->callTool($token, 'list_posts')->assertOk()->assertJsonPath('result.isError', false);

    $this->callTool($token, 'create_post', ['text' => 'Hello', 'channels' => [$this->channel->id]])
        ->assertOk()
        ->assertJsonPath('result.isError', true)
        ->assertJsonPath('result.structuredContent.code', 'insufficient_scope')
        ->assertJsonPath('result.structuredContent.required_scope', 'posts:write');

    $this->callTool($token, 'list_channels')->assertJsonPath('result.structuredContent.required_scope', 'channels:read');

    expect(Post::query()->count())->toBe(0);
});

/*
| Roles: the token never does more than the member may
*/
it('lets a viewer read and nothing else', function () {
    $viewer = $this->member($this->team, TeamRole::Viewer);
    $post = $this->draft($this->user, $this->team, [$this->channel]);

    $this->actingThroughMcp($viewer, $this->team);

    $this->tool(ListPosts::class)->assertOk()->assertStructuredContentCount(1, 'data');
    $this->tool(GetWorkspace::class)->assertOk()->assertStructuredContentPath('can.write_drafts', false);

    $this->tool(CreatePost::class, ['text' => 'Hello', 'channels' => [$this->channel->id]])
        ->assertHasErrors()
        ->assertStructuredContentPath('code', 'role_forbidden');

    $this->tool(DeletePost::class, ['post_id' => $post->id])->assertStructuredContentPath('code', 'role_forbidden');

    expect(Post::query()->count())->toBe(1);
});

it('lets a contributor write drafts but not schedule, publish or touch other people\'s drafts', function () {
    $contributor = $this->member($this->team, TeamRole::Contributor);
    $ownersDraft = $this->draft($this->user, $this->team, [$this->channel], 'By the owner');

    $this->actingThroughMcp($contributor, $this->team);

    $own = $this->tool(CreatePost::class, ['text' => 'My draft', 'channels' => [$this->channel->id]])
        ->assertOk()
        ->assertStructuredContentPath('status', 'draft');

    $ownId = Post::query()->where('author_id', $contributor->id)->sole()->id;
    $own->assertStructuredContentPath('id', $ownId);

    // Asking for a time is refused before anything is written.
    $this->tool(CreatePost::class, ['text' => 'Now please', 'channels' => [$this->channel->id], 'schedule' => ['mode' => 'now']])
        ->assertHasErrors()
        ->assertStructuredContentPath('code', 'role_forbidden')
        ->assertStructuredContentPath('role', 'contributor');

    $this->tool(SchedulePost::class, ['post_id' => $ownId, 'at' => now()->addDay()->toIso8601String()])->assertStructuredContentPath('code', 'role_forbidden');
    $this->tool(PublishPost::class, ['post_id' => $ownId])->assertStructuredContentPath('code', 'role_forbidden');
    $this->tool(UpdatePost::class, ['post_id' => $ownersDraft->id, 'text' => 'Changed'])->assertStructuredContentPath('code', 'role_forbidden');
    $this->tool(DeletePost::class, ['post_id' => $ownersDraft->id])->assertStructuredContentPath('code', 'role_forbidden');

    expect(Post::query()->count())->toBe(2)
        ->and($ownersDraft->fresh()->body)->toBe('By the owner')
        ->and($this->fake->calls)->toBe([]);

    $this->tool(UpdatePost::class, ['post_id' => $ownId, 'text' => 'My better draft'])->assertOk()->assertStructuredContentPath('text', 'My better draft');
});

it('applies a change of role on the next call', function () {
    $editor = $this->member($this->team, TeamRole::Editor);
    $token = $this->connect($editor, $this->team)['access_token'];
    $post = $this->draft($editor, $this->team, [$this->channel]);
    $at = now()->addDay()->toIso8601String();

    $this->team->members()->updateExistingPivot($editor->id, ['role' => TeamRole::Contributor->value]);

    $this->callTool($token, 'schedule_post', ['post_id' => $post->id, 'at' => $at])
        ->assertJsonPath('result.structuredContent.code', 'role_forbidden');

    $this->team->members()->updateExistingPivot($editor->id, ['role' => TeamRole::Editor->value]);

    $this->callTool($token, 'schedule_post', ['post_id' => $post->id, 'at' => $at])
        ->assertJsonPath('result.isError', false)
        ->assertJsonPath('result.structuredContent.status', 'scheduled');
});

/*
| Plan
*/
it('refuses every tool when the workspace\'s plan has no MCP access', function () {
    [$user, $team] = $this->workspace();
    // Free includes MCP, so a plan without it is made with an override.
    $team->forceFill(['limit_overrides' => ['mcp.access' => ['value' => false]]])->save();
    app(Entitlements::class)->flush();

    $this->actingThroughMcp($user, $team);

    $this->tool(GetWorkspace::class)
        ->assertHasErrors()
        ->assertStructuredContentPath('code', 'feature_not_in_plan')
        ->assertStructuredContentPath('status', 402)
        ->assertStructuredContentPath('feature', 'mcp');
});

it('counts tool calls against the plan\'s API calls and stops at the limit', function () {
    $this->team->forceFill(['limit_overrides' => [...$this->team->limit_overrides, Limit::ApiCallsMonthly->value => ['value' => 2]]])->save();
    $this->actingThroughMcp($this->user, $this->team);

    $this->tool(GetWorkspace::class)->assertOk()->assertStructuredContentPath('usage.api_calls_per_month.used', 1);
    $this->tool(GetWorkspace::class)->assertOk()->assertStructuredContentPath('usage.api_calls_per_month.remaining', 0);

    $this->tool(GetWorkspace::class)
        ->assertHasErrors()
        ->assertStructuredContentPath('code', 'plan_limit_reached')
        ->assertStructuredContentPath('limit', 'api_calls_per_month');
});

/*
| Connected apps: see and revoke
*/
it('lists connected apps in settings and revokes one at once', function () {
    $tokens = $this->connect($this->user, $this->team, ['workspace:read', 'posts:read']);

    $this->actingAs($this->user)
        ->get('/settings/connected-apps')
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('settings/connected-apps')
            ->where('serverUrl', url('/mcp'))
            ->has('apps', 1)
            ->where('apps.0.app', 'Claude')
            ->where('apps.0.client_id', $tokens['client_id'])
            ->where('apps.0.workspace', ['id' => $this->team->id, 'name' => $this->team->name])
            ->where('apps.0.scopes', [['id' => 'workspace:read', 'label' => 'See the workspace'], ['id' => 'posts:read', 'label' => 'See posts']])
            ->etc());

    $this->callTool($tokens['access_token'], 'get_workspace')->assertOk();

    $this->actingAs($this->user)
        ->delete("/settings/connected-apps/{$tokens['client_id']}", ['workspace' => $this->team->id])
        ->assertRedirect();

    // The very next request is refused, and the refresh token is dead too.
    $this->callTool($tokens['access_token'], 'get_workspace')->assertUnauthorized();
    $this->post('/oauth/token', ['grant_type' => 'refresh_token', 'client_id' => $tokens['client_id'], 'refresh_token' => $tokens['refresh_token']])->assertStatus(400);

    expect(Passport::token()->newQuery()->where('revoked', false)->count())->toBe(0)
        ->and(auditEntry('mcp.app.revoked')?->team_id)->toBe($this->team->id);

    $this->actingAs($this->user)
        ->get('/settings/connected-apps')
        ->assertInertia(fn (Assert $page) => $page->has('apps', 0)->etc());
});

it('shows one connection per workspace and revokes only the one asked for', function () {
    [, $second] = $this->mcpWorkspace();
    $second->members()->attach($this->user, ['role' => TeamRole::Owner->value]);

    $client = $this->registerClient();
    $first = $this->connect($this->user, $this->team, clientId: $client);
    $other = $this->connect($this->user->fresh(), $second, clientId: $client);

    $this->actingAs($this->user)
        ->get('/settings/connected-apps')
        ->assertInertia(fn (Assert $page) => $page->has('apps', 2)->etc());

    $this->delete("/settings/connected-apps/{$client}", ['workspace' => $second->id])->assertRedirect();

    $this->callTool($other['access_token'], 'get_workspace')->assertUnauthorized();
    $this->callTool($first['access_token'], 'get_workspace')->assertOk()->assertJsonPath('result.structuredContent.id', $this->team->id);
});

it('does not let one person revoke another person\'s app', function () {
    $tokens = $this->connect($this->user, $this->team);
    [$stranger] = $this->workspace();

    $this->actingAs($stranger)->delete("/settings/connected-apps/{$tokens['client_id']}")->assertNotFound();
    $this->actingAs($stranger)->get('/settings/connected-apps')->assertInertia(fn (Assert $page) => $page->has('apps', 0)->etc());

    $this->callTool($tokens['access_token'], 'get_workspace')->assertOk();
});
