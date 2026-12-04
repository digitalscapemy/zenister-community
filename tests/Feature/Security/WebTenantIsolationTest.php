<?php

use App\Entitlements\Feature;
use App\Entitlements\Limit;
use App\Enums\TeamRole;
use App\Models\Flow;
use App\Models\InboxThread;
use App\Models\Media;
use App\Models\Post;
use App\Models\PostTarget;
use App\Models\SavedReply;
use App\Models\User;
use App\Models\WebhookEndpoint;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Http;
use Tests\Feature\Flows\Support\BuildsFlows;

uses(BuildsFlows::class);

/*
| Workspace isolation of the signed-in app: an owner of workspace A uses
| IDs of workspace B, in the address and in the body. Nothing of B may be
| read, changed or tied to a record of A.
*/

beforeEach(function () {
    $this->withoutVite();
    $this->travelTo(CarbonImmutable::parse('2026-11-18 02:00:00', 'UTC'));
    Http::preventStrayRequests();
    $this->fakeDns();
    $this->commentingPlatform();

    [$this->user, $this->team] = $this->workspace();
    [$this->stranger, $this->other] = $this->workspace();

    $entitlements = [
        Limit::ActiveFlows->value => 5,
        Limit::Channels->value => 5,
        Limit::PostsMonthly->value => 100,
        Limit::Members->value => 5,
        Feature::Api->value => true,
        Feature::Inbox->value => true,
        Feature::Insights->value => true,
    ];

    $this->planFor($this->team, $entitlements);
    $this->planFor($this->other, $entitlements);

    $this->mine = $this->fakeChannel($this->team, ['name' => 'Mine']);
    $this->theirs = $this->fakeChannel($this->other, ['name' => 'Theirs']);

    $this->base = '/app';
    $this->actingAs($this->user);
});

it('answers 404 for records of another workspace named in the address', function () {
    $post = $this->draft($this->stranger, $this->other, [$this->theirs]);
    $target = PostTarget::query()->where('post_id', $post->id)->sole();
    $media = Media::factory()->create(['team_id' => $this->other->id]);
    $thread = InboxThread::factory()->create(['channel_id' => $this->theirs->id]);
    $flow = $this->flow($this->stranger, $this->other, ['type' => 'post_published', 'config' => []], [['type' => 'add_first_comment', 'config' => ['text' => 'Hi']]]);
    $reply = SavedReply::query()->create(['team_id' => $this->other->id, 'created_by' => $this->stranger->id, 'title' => 'Thanks', 'body' => 'Thank you!']);
    $endpoint = WebhookEndpoint::factory()->create(['team_id' => $this->other->id]);

    $this->getJson("{$this->base}/posts/{$post->id}")->assertNotFound();
    $this->putJson("{$this->base}/posts/{$post->id}", ['text' => 'Taken over'])->assertNotFound();
    $this->deleteJson("{$this->base}/posts/{$post->id}")->assertNotFound();
    $this->postJson("{$this->base}/posts/{$post->id}/publish")->assertNotFound();
    $this->postJson("{$this->base}/posts/{$post->id}/duplicate")->assertNotFound();
    $this->postJson("{$this->base}/posts/{$post->id}/targets/{$target->id}/retry")->assertNotFound();

    $this->getJson("{$this->base}/media/{$media->id}")->assertNotFound();
    $this->patchJson("{$this->base}/media/{$media->id}", ['alt_text' => 'x'])->assertNotFound();
    $this->deleteJson("{$this->base}/media/{$media->id}")->assertNotFound();

    $this->getJson("{$this->base}/channels/{$this->theirs->id}/queue-slots")->assertNotFound();
    $this->putJson("{$this->base}/channels/{$this->theirs->id}/queue-slots", ['slots' => [['weekday' => 1, 'time' => '09:00']]])->assertNotFound();
    $this->post("{$this->base}/channels/{$this->theirs->id}/pause")->assertNotFound();
    $this->delete("{$this->base}/channels/{$this->theirs->id}", ['name' => 'Theirs'])->assertNotFound();

    $this->getJson("{$this->base}/inbox/threads/{$thread->id}")->assertNotFound();
    $this->patchJson("{$this->base}/inbox/threads/{$thread->id}", ['status' => 'done'])->assertNotFound();
    $this->postJson("{$this->base}/inbox/threads/{$thread->id}/replies", ['text' => 'Hello'])->assertNotFound();
    $this->putJson("{$this->base}/inbox/saved-replies/{$reply->id}", ['title' => 'x', 'body' => 'y'])->assertNotFound();
    $this->deleteJson("{$this->base}/inbox/saved-replies/{$reply->id}")->assertNotFound();

    $this->getJson("{$this->base}/flows/{$flow->id}/runs")->assertNotFound();
    $this->post("{$this->base}/flows/{$flow->id}/disable")->assertNotFound();
    $this->delete("{$this->base}/flows/{$flow->id}")->assertNotFound();

    $this->patch("/settings/workspaces/{$this->team->slug}/webhooks/{$endpoint->id}", ['status' => 'paused'])->assertNotFound();
    $this->delete("/settings/workspaces/{$this->team->slug}/webhooks/{$endpoint->id}")->assertNotFound();
    $this->post("/settings/workspaces/{$this->team->slug}/webhooks/{$endpoint->id}/secret")->assertNotFound();

    expect($post->fresh()->body)->toBe('Hello world')
        ->and(Flow::query()->whereKey($flow->id)->exists())->toBeTrue()
        ->and(WebhookEndpoint::query()->whereKey($endpoint->id)->exists())->toBeTrue()
        ->and($thread->fresh()->status->value)->toBe('open');
});

it('refuses the workspace pages of a workspace the user is not a member of', function () {
    foreach (['plan', 'inbox', 'insights', 'flows', 'channels', 'posts', 'media', 'batches'] as $page) {
        $this->get("/app/{$page}?workspace={$this->other->slug}")->assertForbidden();
    }

    foreach (['', '/api-keys', '/webhooks'] as $page) {
        $this->get("/settings/workspaces/{$this->other->slug}{$page}")->assertForbidden();
    }

    // The refused visit did not make the other workspace the current one.
    expect($this->user->fresh()->current_team_id)->toBe($this->team->id);
});

it('does not tie a post to a channel or a file of another workspace', function () {
    $media = Media::factory()->create(['team_id' => $this->other->id]);

    $this->postJson("{$this->base}/posts", [
        'text' => 'Hello',
        'targets' => [['channel_id' => $this->theirs->id]],
    ])->assertUnprocessable()->assertJsonValidationErrors('targets.0.channel_id');

    $this->postJson("{$this->base}/posts", [
        'text' => 'Hello',
        'media' => [['media_id' => $media->id]],
        'targets' => [['channel_id' => $this->mine->id]],
    ])->assertUnprocessable()->assertJsonValidationErrors('media.0.media_id');

    $this->postJson("{$this->base}/posts", [
        'text' => 'Hello',
        'targets' => [['channel_id' => $this->mine->id, 'media' => [['media_id' => $media->id]]]],
    ])->assertUnprocessable()->assertJsonValidationErrors('targets.0.media.0.media_id');

    expect(Post::query()->where('team_id', $this->team->id)->count())->toBe(0)
        ->and(PostTarget::query()->where('channel_id', $this->theirs->id)->count())->toBe(0);
});

it('does not accept channels of another workspace in a batch, a flow, a webhook filter or the queue preview', function () {
    $this->postJson("{$this->base}/batches", ['source' => 'grid', 'blank' => 1, 'channel_ids' => [$this->theirs->id]])
        ->assertUnprocessable()
        ->assertJsonValidationErrors('channel_ids');

    $this->post("{$this->base}/flows", [
        'name' => 'Cross-post',
        'trigger' => ['type' => 'post_published', 'config' => ['channel_ids' => [$this->theirs->id]]],
        'conditions' => [['type' => 'channel', 'operator' => 'is', 'value' => [$this->theirs->id]]],
        'actions' => [['type' => 'add_first_comment', 'delay_minutes' => 0, 'config' => ['text' => 'Hi']]],
    ])->assertSessionHasErrors(['trigger.channel_ids', 'conditions.0.value']);

    // A feed that writes posts: the post's channels, and a feed of the other workspace.
    $feed = $this->source($this->stranger, $this->other, [['guid' => 'a', 'title' => 'An item']]);

    $this->post("{$this->base}/flows", [
        'name' => 'Feed to their channel',
        'trigger' => ['type' => 'source_item_found', 'config' => ['source_id' => $feed->id]],
        'conditions' => [],
        'actions' => [['type' => 'create_post', 'delay_minutes' => 0, 'config' => ['mode' => 'queue', 'channel_ids' => [$this->theirs->id], 'text_template' => '{{item.title}}']]],
    ])->assertSessionHasErrors(['trigger.source_id']);

    $own = $this->source($this->user, $this->team, [['guid' => 'a', 'title' => 'An item']], 'https://feeds.example.org/own.xml');

    $this->post("{$this->base}/flows", [
        'name' => 'Feed to their channel',
        'trigger' => ['type' => 'source_item_found', 'config' => ['source_id' => $own->id]],
        'conditions' => [],
        'actions' => [['type' => 'create_post', 'delay_minutes' => 0, 'config' => ['mode' => 'queue', 'channel_ids' => [$this->theirs->id], 'text_template' => '{{item.title}}']]],
    ])->assertSessionHasErrors(['actions.0.config.channel_ids']);

    $this->post("/settings/workspaces/{$this->team->slug}/webhooks", [
        'url' => 'https://hooks.example.com/zenister',
        'events' => ['post.published'],
        'channel_ids' => [$this->theirs->id],
    ])->assertSessionHasErrors('channel_ids');

    $this->getJson("{$this->base}/channels/queue/preview?channels={$this->theirs->id}")
        ->assertOk()
        ->assertJsonCount(0, 'data');

    $this->postJson("{$this->base}/insights/best-time/slots", [
        'channel' => $this->theirs->id,
        'cells' => [['weekday' => 1, 'hour' => 9]],
    ])->assertNotFound();

    expect(Flow::query()->where('team_id', $this->team->id)->count())->toBe(0)
        ->and(WebhookEndpoint::query()->where('team_id', $this->team->id)->count())->toBe(0);
});

it('does not assign a conversation to someone outside the workspace, or change conversations of another one', function () {
    $thread = InboxThread::factory()->create(['channel_id' => $this->mine->id]);
    $outsider = User::factory()->create();

    $this->patchJson("{$this->base}/inbox/threads/{$thread->id}", ['assignee_id' => $outsider->id])
        ->assertStatus(422)
        ->assertJsonPath('code', 'unknown_reference');

    $this->postJson("{$this->base}/inbox/threads/bulk", ['ids' => [$thread->id], 'action' => 'assign', 'assignee_id' => $this->stranger->id])
        ->assertOk()
        ->assertJsonCount(0, 'data');

    expect($thread->fresh()->assignee_id)->toBeNull();

    // Threads of the other workspace are not touched by a bulk action either.
    $foreign = InboxThread::factory()->create(['channel_id' => $this->theirs->id]);

    $this->postJson("{$this->base}/inbox/threads/bulk", ['ids' => [$foreign->id], 'action' => 'done'])->assertOk()->assertJsonCount(0, 'data');

    expect($foreign->fresh()->status->value)->toBe('open');
});

it('holds a member to their role inside their own workspace', function () {
    $viewer = $this->member($this->team, TeamRole::Viewer);
    $contributor = $this->member($this->team, TeamRole::Contributor);
    $post = $this->draft($this->user, $this->team, [$this->mine]);

    $this->actingAs($viewer);

    $this->postJson("{$this->base}/posts", ['text' => 'Hello'])->assertForbidden();
    $this->putJson("{$this->base}/channels/{$this->mine->id}/queue-slots", ['slots' => []])->assertForbidden();
    $this->post("{$this->base}/channels/{$this->mine->id}/pause")->assertForbidden();
    $this->post("{$this->base}/flows", ['name' => 'x'])->assertForbidden();
    $this->postJson("{$this->base}/insights/best-time/slots", ['channel' => $this->mine->id, 'cells' => [['weekday' => 1, 'hour' => 9]]])->assertStatus(422);
    $this->get("/settings/workspaces/{$this->team->slug}/api-keys")->assertForbidden();
    $this->get("/settings/workspaces/{$this->team->slug}/webhooks")->assertForbidden();
    $this->post("/settings/workspaces/{$this->team->slug}/invitations", ['email' => 'a@example.com', 'role' => 'viewer'])->assertForbidden();

    $this->actingAs($contributor);

    // Another member's draft, and anything that puts a post on a channel's timeline.
    $this->putJson("{$this->base}/posts/{$post->id}", ['text' => 'Mine now'])->assertForbidden();
    $this->deleteJson("{$this->base}/posts/{$post->id}")->assertForbidden();
    $this->postJson("{$this->base}/posts/{$post->id}/schedule", ['at' => '2026-12-01T09:00'])->assertForbidden();
    $this->postJson("{$this->base}/posts/{$post->id}/publish")->assertForbidden();
    $this->postJson("{$this->base}/posts/{$post->id}/queue")->assertForbidden();

    expect($post->fresh()->body)->toBe('Hello world');
});
