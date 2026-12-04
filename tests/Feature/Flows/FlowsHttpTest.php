<?php

use App\Entitlements\Limit;
use App\Enums\TeamRole;
use App\Flows\Contracts\InboxGateway;
use App\Flows\FlowStatus;
use App\Flows\Inbox\MissingInbox;
use App\Models\Flow;
use App\Models\Source;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Http;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Feature\Flows\Support\BuildsFlows;
use Tests\Feature\Flows\Support\Feed;

uses(BuildsFlows::class);

beforeEach(function () {
    $this->withoutVite();
    $this->travelTo(CarbonImmutable::parse('2026-11-18 02:00:00', 'UTC'));
    Http::preventStrayRequests();
    $this->fakeDns();

    [$this->user, $this->team] = $this->workspace();
    $this->commentingPlatform();
    $this->fakeMedia();
    $this->channel = $this->fakeChannel($this->team, ['name' => 'Ada on X']);
    $this->base = '/app/flows';
});

/** What the builder sends for "published -> first comment". */
function firstCommentFlow(array $overrides = []): array
{
    return [
        'name' => 'Link in the comments',
        'trigger' => ['type' => 'post_published', 'config' => ['channel_ids' => []]],
        'conditions' => [],
        'actions' => [['type' => 'add_first_comment', 'delay_minutes' => 0, 'config' => ['text' => 'Link: acme.io']]],
        ...$overrides,
    ];
}

it('sends guests to the login page', function () {
    $this->get($this->base)->assertRedirect(route('login'));
});

it('shows the flows page with flows, feeds, channels, the catalog and the plan limit', function () {
    $this->planFor($this->team, [Limit::ActiveFlows->value => 3, Limit::Channels->value => 5, Limit::PostsMonthly->value => 100]);

    $source = $this->source($this->user, $this->team, [['guid' => 'a', 'title' => 'An item']]);
    $flow = $this->flow($this->user, $this->team, ['type' => 'post_published', 'config' => []], [['type' => 'add_first_comment', 'config' => ['text' => 'Hi']]]);
    $this->flow($this->user, $this->team, ['type' => 'source_item_found', 'config' => ['source_id' => $source->id]], [[
        'type' => 'create_post', 'config' => ['mode' => 'draft', 'channel_ids' => [$this->channel->id], 'text_template' => '{{item.title}}'],
    ]], enable: false, name: 'Blog to drafts');

    $post = $this->scheduled($this->user, $this->team, [$this->channel]);
    $this->makeDue($post);
    $this->tick();

    $this->actingAs($this->user)
        ->get($this->base)
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('flows')
            ->has('flows', 2)
            ->where('flows.0.name', 'Blog to drafts')
            ->where('flows.0.status', 'paused')
            ->where('flows.1.id', $flow->id)
            ->where('flows.1.status', 'active')
            ->where('flows.1.runs_this_week', 1)
            ->where('flows.1.last_run_status', 'succeeded')
            ->where('flows.1.trigger.type', 'post_published')
            ->where('flows.1.signing_secret', fn ($secret) => str_starts_with($secret, 'whsec_'))
            ->has('sources', 1)
            ->where('sources.0.title', 'Acme blog')
            ->where('sources.0.used_by', ['Blog to drafts'])
            ->where('sources.0.items.0.title', 'An item')
            ->has('channels', 1)
            ->where('channels.0.name', 'Ada on X')
            ->has('catalog.triggers', 4)
            ->has('catalog.actions', 8)
            ->has('catalog.recipes', 4)
            ->where('catalog.inbox_available', true)
            ->where('catalog.recipes.3.available', true)
            ->where('limit', ['used' => 1, 'allowed' => 3])
            ->where('can.manage', true));
});

it('lets a viewer look but not touch, and never shows them the signing secret', function () {
    $flow = $this->flow($this->user, $this->team, ['type' => 'post_published', 'config' => []], [['type' => 'add_first_comment', 'config' => ['text' => 'Hi']]]);
    $viewer = $this->member($this->team, TeamRole::Viewer);

    $this->actingAs($viewer)->get($this->base)->assertOk()->assertInertia(fn (Assert $page) => $page
        ->where('can.manage', false)
        ->where('flows.0.signing_secret', null));

    $this->actingAs($viewer)->getJson("{$this->base}/{$flow->id}/runs")->assertOk();

    $this->actingAs($viewer)->post($this->base, firstCommentFlow())->assertForbidden();
    $this->actingAs($viewer)->put("{$this->base}/{$flow->id}", firstCommentFlow())->assertForbidden();
    $this->actingAs($viewer)->post("{$this->base}/{$flow->id}/disable")->assertForbidden();
    $this->actingAs($viewer)->post("{$this->base}/{$flow->id}/enable")->assertForbidden();
    $this->actingAs($viewer)->post("{$this->base}/{$flow->id}/duplicate")->assertForbidden();
    $this->actingAs($viewer)->delete("{$this->base}/{$flow->id}")->assertForbidden();
    $this->actingAs($viewer)->post("{$this->base}/sources", ['url' => Feed::URL])->assertForbidden();

    expect($flow->fresh()->status)->toBe(FlowStatus::Active);
});

it('creates a flow switched off, and on when the builder asks for it', function () {
    $this->actingAs($this->user)->post($this->base, firstCommentFlow())->assertRedirect($this->base);

    $flow = Flow::query()->sole();

    expect($flow->status)->toBe(FlowStatus::Paused)
        ->and($flow->created_by)->toBe($this->user->id)
        ->and($flow->actions)->toBe([['type' => 'add_first_comment', 'config' => ['text' => 'Link: acme.io'], 'delay_minutes' => 0]])
        ->and($flow->signing_secret)->toStartWith('whsec_')
        ->and(auditEntry('flow.created')?->subject_id)->toBe($flow->id);

    $this->actingAs($this->user)->post($this->base, firstCommentFlow(['name' => 'On from the start', 'enabled' => true]))->assertRedirect($this->base);

    expect(Flow::query()->where('name', 'On from the start')->sole()->status)->toBe(FlowStatus::Active)
        ->and(auditEntry('flow.enabled'))->not->toBeNull();
});

it('refuses a flow that is not complete or does not fit together', function (array $overrides, string $error) {
    $this->actingAs($this->user)
        ->post($this->base, firstCommentFlow($overrides))
        ->assertSessionHasErrors($error);

    expect(Flow::query()->count())->toBe(0);
})->with([
    'no name' => [['name' => ' '], 'name'],
    'no trigger' => [['trigger' => ['type' => 'moon_phase']], 'trigger.type'],
    'no actions' => [['actions' => []], 'actions'],
    'empty text' => [['actions' => [['type' => 'add_first_comment', 'config' => ['text' => '']]]], 'actions.0.config.text'],
    'action of another trigger' => [['actions' => [['type' => 'create_post', 'config' => ['mode' => 'draft', 'text_template' => 'x']]]], 'actions.0.type'],
    'condition of another trigger' => [['conditions' => [['type' => 'has_image', 'operator' => 'is', 'value' => true]]], 'conditions.0.type'],
    'bad hours' => [['actions' => [['type' => 'repost_after', 'config' => ['hours' => 0]]]], 'actions.0.config.hours'],
    'webhook to a private address' => [['actions' => [['type' => 'send_webhook', 'config' => ['url' => 'https://127.0.0.1/hook']]]], 'actions.0.config.url'],
    'webhook over http' => [['actions' => [['type' => 'send_webhook', 'config' => ['url' => 'http://hooks.acme.io/hook']]]], 'actions.0.config.url'],
    'too long a wait' => [['actions' => [['type' => 'add_first_comment', 'delay_minutes' => 99999, 'config' => ['text' => 'x']]]], 'actions.0.delay_minutes'],
    'unknown feed' => [['trigger' => ['type' => 'source_item_found', 'config' => ['source_id' => '11111111-1111-4111-8111-111111111111']], 'actions' => [['type' => 'notify', 'config' => ['message' => 'x']]]], 'trigger.source_id'],
]);

it('refuses channels and feeds of another workspace', function () {
    [$stranger, $elsewhere] = $this->workspace();
    $theirChannel = $this->fakeChannel($elsewhere);
    $theirSource = $this->source($stranger, $elsewhere);

    $this->actingAs($this->user->fresh())
        ->post($this->base, firstCommentFlow(['trigger' => ['type' => 'post_published', 'config' => ['channel_ids' => [$theirChannel->id]]]]))
        ->assertSessionHasErrors('trigger.channel_ids');

    $this->actingAs($this->user->fresh())
        ->post($this->base, [
            'name' => 'Theirs',
            'trigger' => ['type' => 'source_item_found', 'config' => ['source_id' => $theirSource->id]],
            'actions' => [['type' => 'create_post', 'config' => ['mode' => 'draft', 'channel_ids' => [$theirChannel->id], 'text_template' => 'x']]],
        ])
        ->assertSessionHasErrors(['trigger.source_id']);

    expect(Flow::query()->count())->toBe(0);
});

it('does not reach a flow or a feed of another workspace', function () {
    [$stranger, $elsewhere] = $this->workspace();
    $theirs = $this->flow($stranger, $elsewhere, ['type' => 'post_published', 'config' => []], [['type' => 'add_first_comment', 'config' => ['text' => 'Hi']]]);
    $theirSource = $this->source($stranger, $elsewhere);

    $me = $this->user->fresh();
    $me->switchTeam($this->team);

    $this->actingAs($me)->getJson("{$this->base}/{$theirs->id}/runs")->assertNotFound();
    $this->actingAs($me)->put("{$this->base}/{$theirs->id}", firstCommentFlow())->assertNotFound();
    $this->actingAs($me)->post("{$this->base}/{$theirs->id}/disable")->assertNotFound();
    $this->actingAs($me)->delete("{$this->base}/{$theirs->id}")->assertNotFound();
    $this->actingAs($me)->delete("{$this->base}/sources/{$theirSource->id}")->assertNotFound();
    $this->actingAs($me)->post("{$this->base}/sources/{$theirSource->id}/check")->assertNotFound();
    $this->actingAs($me)->getJson("{$this->base}/not-a-uuid/runs")->assertNotFound();

    expect($theirs->fresh()->status)->toBe(FlowStatus::Active)->and(Source::query()->count())->toBe(1);
});

it('saves changes, bumps the version, and writes every step to the audit log', function () {
    $this->actingAs($this->user)->post($this->base, firstCommentFlow(['enabled' => true]));
    $flow = Flow::query()->sole();

    $this->actingAs($this->user)
        ->put("{$this->base}/{$flow->id}", firstCommentFlow(['name' => 'Renamed', 'actions' => [
            ['type' => 'add_first_comment', 'config' => ['text' => 'New text']],
            ['type' => 'delete_after', 'config' => ['hours' => 24]],
        ]]))
        ->assertRedirect($this->base);

    $flow->refresh();

    expect($flow->name)->toBe('Renamed')
        ->and($flow->version)->toBe(2)
        ->and($flow->actions)->toHaveCount(2)
        // Saving does not switch a flow off.
        ->and($flow->status)->toBe(FlowStatus::Active)
        ->and(auditEntry('flow.updated')?->changes['fields_changed'])->toBe(['name', 'actions']);

    // The builder's switch turned off: saving switches the flow off too.
    $this->actingAs($this->user)->put("{$this->base}/{$flow->id}", firstCommentFlow(['name' => 'Renamed', 'enabled' => false]));
    expect($flow->fresh()->status)->toBe(FlowStatus::Paused)->and(auditEntry('flow.disabled')?->subject_id)->toBe($flow->id);

    $this->actingAs($this->user)->post("{$this->base}/{$flow->id}/enable")->assertRedirect($this->base);
    $this->actingAs($this->user)->post("{$this->base}/{$flow->id}/disable")->assertRedirect($this->base);
    expect($flow->fresh()->status)->toBe(FlowStatus::Paused);

    $this->actingAs($this->user)->post("{$this->base}/{$flow->id}/enable")->assertRedirect($this->base);
    expect($flow->fresh()->status)->toBe(FlowStatus::Active);

    $this->actingAs($this->user)->post("{$this->base}/{$flow->id}/duplicate")->assertRedirect($this->base);
    $copy = Flow::query()->where('id', '!=', $flow->id)->sole();
    expect($copy->name)->toBe('Copy of Renamed')
        ->and($copy->status)->toBe(FlowStatus::Paused)
        ->and($copy->signing_secret)->not->toBe($flow->signing_secret);

    $this->actingAs($this->user)->delete("{$this->base}/{$flow->id}")->assertRedirect($this->base);
    expect(Flow::query()->whereKey($flow->id)->exists())->toBeFalse()
        ->and(Flow::withTrashed()->whereKey($flow->id)->exists())->toBeTrue()
        ->and(auditEntry('flow.deleted')?->subject_id)->toBe($flow->id);
});

it('holds the number of active flows to the plan, and still saves the flow', function () {
    $this->planFor($this->team, [Limit::ActiveFlows->value => 1, Limit::Channels->value => 5, Limit::PostsMonthly->value => 100]);

    $this->actingAs($this->user)->post($this->base, firstCommentFlow(['name' => 'First', 'enabled' => true]));
    $this->actingAs($this->user)->post($this->base, firstCommentFlow(['name' => 'Second', 'enabled' => true]))->assertRedirect($this->base);

    $second = Flow::query()->where('name', 'Second')->sole();

    expect($second->status)->toBe(FlowStatus::Paused);

    $this->actingAs($this->user)
        ->from($this->base)
        ->post("{$this->base}/{$second->id}/enable")
        ->assertRedirect($this->base)
        ->assertSessionHasErrors('entitlement');

    expect($second->fresh()->status)->toBe(FlowStatus::Paused);

    // Switching the first one off frees the place.
    $this->actingAs($this->user)->post("{$this->base}/".Flow::query()->where('name', 'First')->sole()->id.'/disable');
    $this->actingAs($this->user)->post("{$this->base}/{$second->id}/enable")->assertSessionHasNoErrors();

    expect($second->fresh()->status)->toBe(FlowStatus::Active);
});

it('saves a flow that needs the Inbox but does not switch it on while the Inbox is missing', function () {
    // A build without the Inbox.
    app()->bind(InboxGateway::class, MissingInbox::class);

    $keyword = [
        'name' => 'Price replies',
        'trigger' => ['type' => 'message_keyword_matched', 'config' => ['keywords' => ['price'], 'kinds' => ['comment']]],
        'actions' => [['type' => 'reply_comment', 'config' => ['text' => 'See the link in our bio']]],
        'enabled' => true,
    ];

    $this->actingAs($this->user)->post($this->base, $keyword)->assertRedirect($this->base);
    $flow = Flow::query()->sole();

    expect($flow->status)->toBe(FlowStatus::Paused)->and($flow->needsInbox())->toBeTrue();

    $this->actingAs($this->user)->from($this->base)->post("{$this->base}/{$flow->id}/enable")->assertSessionHasErrors('flow');
    expect($flow->fresh()->status)->toBe(FlowStatus::Paused);

    // With the Inbox in place it switches on.
    $this->fakeInbox();
    $this->actingAs($this->user)->post("{$this->base}/{$flow->id}/enable")->assertSessionHasNoErrors();
    expect($flow->fresh()->status)->toBe(FlowStatus::Active);

    $this->actingAs($this->user)->get($this->base)->assertInertia(fn (Assert $page) => $page
        ->where('catalog.inbox_available', true)
        ->where('catalog.recipes.3.available', true));
});

it('returns the run history of a flow with each step and its error', function () {
    $flow = $this->flow($this->user, $this->team, ['type' => 'post_published', 'config' => []], [
        ['type' => 'add_first_comment', 'config' => ['text' => 'Hi']],
        ['type' => 'delete_after', 'config' => ['hours' => 24]],
    ]);

    $post = $this->scheduled($this->user, $this->team, [$this->channel], '+1 hour', 'A post');
    $this->makeDue($post);
    $this->tick();

    $this->actingAs($this->user)
        ->getJson("{$this->base}/{$flow->id}/runs")
        ->assertOk()
        ->assertJsonPath('total', 0)
        ->assertJsonPath('shown', 1)
        ->assertJsonPath('data.0.status', 'running')
        ->assertJsonPath('data.0.waiting', true)
        ->assertJsonPath('data.0.trigger.summary', 'Published on Ada on X: A post')
        ->assertJsonPath('data.0.steps.0.status', 'succeeded')
        ->assertJsonPath('data.0.steps.0.output.comment_id', 'comment-1')
        ->assertJsonPath('data.0.steps.1.status', 'waiting')
        ->assertJsonPath('data.0.steps.1.type', 'delete_after')
        ->assertJsonPath('data.0.steps.1.wait_until', fn ($at) => is_string($at));
});

it('adds a feed, checks it now and removes it', function () {
    $this->serveFeed([['guid' => 'a', 'title' => 'An item']]);

    $this->actingAs($this->user)
        ->post("{$this->base}/sources", ['url' => Feed::URL, 'interval_minutes' => 60])
        ->assertRedirect($this->base)
        ->assertSessionHasNoErrors();

    $source = Source::query()->sole();
    expect($source->poll_interval_seconds)->toBe(3600);

    $this->serveFeed([['guid' => 'b', 'title' => 'Another'], ['guid' => 'a', 'title' => 'An item']]);
    $this->actingAs($this->user)->post("{$this->base}/sources/{$source->id}/check")->assertRedirect($this->base);

    expect($source->items()->count())->toBe(2);

    $this->serveRaw(Http::response('', 404));
    $this->actingAs($this->user)->post("{$this->base}/sources/{$source->id}/check")->assertRedirect($this->base);
    expect($source->fresh()->last_error)->toBe('The feed answered with an error (404).');

    $this->actingAs($this->user)->delete("{$this->base}/sources/{$source->id}")->assertRedirect($this->base);
    expect(Source::query()->count())->toBe(0);
});

it('says why a feed cannot be added', function () {
    Http::fake(['https://page.acme.io/*' => Http::response('<html></html>')]);

    $this->actingAs($this->user)
        ->post("{$this->base}/sources", ['url' => 'https://page.acme.io/'])
        ->assertSessionHasErrors(['url' => 'That address does not hold an RSS or Atom feed.']);

    $this->actingAs($this->user)
        ->post("{$this->base}/sources", ['url' => 'https://localhost/feed'])
        ->assertSessionHasErrors('url');
});
