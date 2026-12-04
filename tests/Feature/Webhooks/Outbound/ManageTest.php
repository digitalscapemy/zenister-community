<?php

use App\Actions\Webhooks\CreateWebhookEndpoint;
use App\Actions\Webhooks\RedeliverWebhook;
use App\Actions\Webhooks\SendTestWebhook;
use App\Actions\Webhooks\UpdateWebhookEndpoint;
use App\Enums\TeamRole;
use App\Enums\WebhookDeliveryStatus;
use App\Enums\WebhookEndpointStatus;
use App\Exceptions\FeatureNotInPlan;
use App\Exceptions\Webhooks\InvalidWebhookState;
use App\Jobs\DeliverWebhookJob;
use App\Models\WebhookDelivery;
use App\Models\WebhookEndpoint;
use App\Support\SafeHttp;
use App\Webhooks\WebhookSignature;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Validation\ValidationException;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Feature\Webhooks\Outbound\SendsWebhooks;

uses(SendsWebhooks::class);

beforeEach(function () {
    $this->freezeSecond();
    [$this->user, $this->team] = $this->workspace();
    $this->setUpWebhooks($this->team);
    Queue::fake([DeliverWebhookJob::class]);
    $this->actingAs($this->user);
    // The page is rendered without looking its script up in the built assets.
    $this->withoutVite();
    $this->base = "/settings/workspaces/{$this->team->slug}/webhooks";
});

afterEach(fn () => SafeHttp::resolveUsing(null));

/*
| The page
*/
it('shows the page with endpoints, their recent deliveries and the event catalogue', function () {
    Http::fake(['*' => Http::response('nope', 500)]);

    $hook = $this->endpoint($this->team, ['post.published', 'post.failed'], ['url' => 'https://hooks.example.org/in', 'description' => 'Production']);
    app(SendTestWebhook::class)->handle($this->user, $hook);

    $this->get($this->base)->assertOk()->assertInertia(fn (Assert $page) => $page
        ->component('settings/webhooks')
        ->where('team.slug', $this->team->slug)
        ->has('endpoints', 1)
        ->where('endpoints.0.id', $hook->id)
        ->where('endpoints.0.url', 'https://hooks.example.org/in')
        ->where('endpoints.0.description', 'Production')
        ->where('endpoints.0.status', 'enabled')
        ->where('endpoints.0.events', ['post.published', 'post.failed'])
        ->where('endpoints.0.consecutive_failures', 0)
        ->missing('endpoints.0.secret')
        ->has('endpoints.0.deliveries', 1)
        ->where('endpoints.0.deliveries.0.event_type', 'webhook.test')
        ->where('endpoints.0.deliveries.0.trigger', 'test')
        ->where('endpoints.0.deliveries.0.status', 'failed')
        ->where('endpoints.0.deliveries.0.attempt', 1)
        ->where('endpoints.0.deliveries.0.response_status', 500)
        ->where('endpoints.0.deliveries.0.response_body_preview', 'nope')
        ->has('events', 20)
        ->where('events.0', ['name' => 'post.scheduled', 'group' => 'Posts', 'description' => 'A post was scheduled or moved to a new time.', 'live' => true])
        ->where('limit', ['used' => 1, 'allowed' => 20])
        ->where('available', true)
        ->where('can.manage', true)
        ->where('secret', null));
});

it('lists only the endpoints of the workspace in the address', function () {
    [, $otherTeam] = $this->workspace();
    $this->endpoint($otherTeam);

    $this->get($this->base)->assertOk()->assertInertia(fn (Assert $page) => $page->has('endpoints', 0));
});

it('says when the plan has no API access', function () {
    $this->withApiAccess($this->team, false);

    $this->get($this->base)->assertOk()->assertInertia(fn (Assert $page) => $page->where('available', false));
});

it('is closed to members who are not an owner or admin, and to outsiders', function (TeamRole $role) {
    $member = $this->member($this->team, $role);
    $hook = $this->endpoint($this->team);

    $this->actingAs($member);

    $this->get($this->base)->assertForbidden();
    $this->post($this->base, ['url' => 'https://hooks.example.org/in', 'events' => ['*']])->assertForbidden();
    $this->patch("{$this->base}/{$hook->id}", ['status' => 'paused'])->assertForbidden();
    $this->post("{$this->base}/{$hook->id}/test")->assertForbidden();
    $this->post("{$this->base}/{$hook->id}/secret")->assertForbidden();
    $this->delete("{$this->base}/{$hook->id}")->assertForbidden();

    expect(WebhookEndpoint::query()->count())->toBe(1)->and($hook->fresh()->status)->toBe(WebhookEndpointStatus::Enabled);
})->with([
    'editor' => TeamRole::Editor,
    'contributor' => TeamRole::Contributor,
    'viewer' => TeamRole::Viewer,
]);

it('lets an admin manage webhooks', function () {
    $this->actingAs($this->member($this->team, TeamRole::Admin));

    $this->get($this->base)->assertOk()->assertInertia(fn (Assert $page) => $page->where('can.manage', true));
    $this->post($this->base, ['url' => 'https://hooks.example.org/in', 'events' => ['*']])->assertRedirect($this->base);

    expect(WebhookEndpoint::query()->count())->toBe(1);
});

it('refuses someone who is not in the workspace', function () {
    [$outsider] = $this->workspace();

    $this->actingAs($outsider)->get($this->base)->assertForbidden();
});

it('guards the actions themselves, not only the page', function () {
    $editor = $this->member($this->team, TeamRole::Editor);
    $hook = $this->endpoint($this->team);

    expect(fn () => app(CreateWebhookEndpoint::class)->handle($editor, $this->team, ['url' => 'https://hooks.example.org/in', 'events' => ['*']]))
        ->toThrow(AuthorizationException::class)
        ->and(fn () => app(UpdateWebhookEndpoint::class)->handle($editor, $hook, ['status' => 'paused']))
        ->toThrow(AuthorizationException::class)
        ->and(fn () => app(SendTestWebhook::class)->handle($editor, $hook))
        ->toThrow(AuthorizationException::class);
});

/*
| Adding
*/
it('adds an endpoint and shows its secret exactly once', function () {
    $this->post($this->base, [
        'url' => 'https://hooks.example.org/zenister',
        'events' => ['post.failed', 'post.published'],
        'description' => 'Production server',
    ])->assertRedirect($this->base);

    $hook = WebhookEndpoint::query()->sole();

    expect($hook->team_id)->toBe($this->team->id)
        ->and($hook->url)->toBe('https://hooks.example.org/zenister')
        // Kept in the order of the catalogue.
        ->and($hook->events)->toBe(['post.published', 'post.failed'])
        ->and($hook->description)->toBe('Production server')
        ->and($hook->status)->toBe(WebhookEndpointStatus::Enabled)
        ->and($hook->created_by)->toBe($this->user->id)
        ->and($hook->secret)->toStartWith('whsec_');

    $this->get($this->base)->assertInertia(fn (Assert $page) => $page
        ->where('secret', ['endpointId' => $hook->id, 'secret' => $hook->secret])
        ->missing('endpoints.0.secret'));

    // Gone on the next visit.
    $this->get($this->base)->assertInertia(fn (Assert $page) => $page->where('secret', null));

    $entry = auditEntry('webhook.created');

    expect($entry->team_id)->toBe($this->team->id)
        ->and($entry->actor_id)->toBe($this->user->id)
        ->and(json_encode($entry->changes))->not->toContain('whsec_');
});

it('stores the secret encrypted', function () {
    $hook = app(CreateWebhookEndpoint::class)->handle($this->user, $this->team, ['url' => 'https://hooks.example.org/in', 'events' => ['*']]);

    $raw = DB::table('webhook_endpoints')->where('id', $hook->id)->value('secret');

    expect($raw)->not->toContain('whsec_')
        ->and(decrypt($raw, false))->toBe($hook->secret)
        ->and($hook->toArray())->not->toHaveKey('secret');
});

it('refuses an address that is not public https', function (string $url) {
    $this->fakeDns(['inside.example.org' => ['10.0.0.5'], 'meta.example.org' => ['169.254.169.254']]);

    $this->post($this->base, ['url' => $url, 'events' => ['*']])->assertSessionHasErrors('url');

    expect(WebhookEndpoint::query()->count())->toBe(0);
})->with([
    'http' => 'http://hooks.example.org/in',
    'private ip literal' => 'https://192.168.1.10/in',
    'loopback literal' => 'https://127.0.0.1/in',
    'localhost' => 'https://localhost/in',
    'resolves to a private network' => 'https://inside.example.org/in',
    'resolves to cloud metadata' => 'https://meta.example.org/latest/meta-data',
    'another port' => 'https://hooks.example.org:8443/in',
    'credentials' => 'https://user:secret@hooks.example.org/in',
    'not an address' => 'hooks',
    'empty' => '',
]);

it('refuses unknown events, no events, and the test event', function (mixed $events) {
    $this->post($this->base, ['url' => 'https://hooks.example.org/in', 'events' => $events])->assertSessionHasErrors('events');

    expect(WebhookEndpoint::query()->count())->toBe(0);
})->with([
    'unknown' => [['post.exploded']],
    'none' => [[]],
    'the test event' => [['webhook.test']],
]);

it('accepts events of features that are not built yet, and "*" for everything', function () {
    $hook = app(CreateWebhookEndpoint::class)->handle($this->user, $this->team, ['url' => 'https://a.example.org/in', 'events' => ['message.received', 'flow_run.failed']]);
    $all = app(CreateWebhookEndpoint::class)->handle($this->user, $this->team, ['url' => 'https://b.example.org/in', 'events' => ['post.published', '*']]);

    expect($hook->events)->toBe(['message.received', 'flow_run.failed'])->and($all->events)->toBe(['*']);
});

it('refuses the same address twice in one workspace, but not in another', function () {
    [$other, $otherTeam] = $this->workspace();
    $this->withApiAccess($otherTeam);

    $input = ['url' => 'https://hooks.example.org/in', 'events' => ['*']];

    app(CreateWebhookEndpoint::class)->handle($this->user, $this->team, $input);

    expect(fn () => app(CreateWebhookEndpoint::class)->handle($this->user, $this->team, $input))->toThrow(ValidationException::class);

    expect(app(CreateWebhookEndpoint::class)->handle($other, $otherTeam, $input)->team_id)->toBe($otherTeam->id);
});

it('stops at twenty endpoints per workspace', function () {
    WebhookEndpoint::factory()->count(20)->create(['team_id' => $this->team->id]);

    $this->post($this->base, ['url' => 'https://one-more.example.org/in', 'events' => ['*']])->assertSessionHasErrors('url');

    expect(WebhookEndpoint::query()->count())->toBe(20);
});

it('needs a plan with API access to add an endpoint', function () {
    $this->withApiAccess($this->team, false);

    expect(fn () => app(CreateWebhookEndpoint::class)->handle($this->user, $this->team, ['url' => 'https://hooks.example.org/in', 'events' => ['*']]))
        ->toThrow(FeatureNotInPlan::class);

    expect(WebhookEndpoint::query()->count())->toBe(0);
});

/*
| Changing
*/
it('changes the address, events and description', function () {
    $hook = $this->endpoint($this->team, ['*'], ['url' => 'https://old.example.org/in']);

    $this->patch("{$this->base}/{$hook->id}", [
        'url' => 'https://new.example.org/in',
        'events' => ['channel.connected'],
        'description' => 'Moved',
    ])->assertRedirect($this->base);

    $hook->refresh();

    expect($hook->url)->toBe('https://new.example.org/in')
        ->and($hook->events)->toBe(['channel.connected'])
        ->and($hook->description)->toBe('Moved')
        ->and(auditEntry('webhook.updated')->changes['fields_changed'])->toContain('url', 'events', 'description');
});

it('checks a changed address like a new one', function () {
    $hook = $this->endpoint($this->team, ['*'], ['url' => 'https://old.example.org/in']);
    $this->endpoint($this->team, ['*'], ['url' => 'https://taken.example.org/in']);

    $this->patch("{$this->base}/{$hook->id}", ['url' => 'https://127.0.0.1/in'])->assertSessionHasErrors('url');
    $this->patch("{$this->base}/{$hook->id}", ['url' => 'https://taken.example.org/in'])->assertSessionHasErrors('url');
    // Saving its own address again is fine.
    $this->patch("{$this->base}/{$hook->id}", ['url' => 'https://old.example.org/in'])->assertSessionHasNoErrors();

    expect($hook->fresh()->url)->toBe('https://old.example.org/in');
});

it('pauses and enables an endpoint', function () {
    $hook = $this->endpoint($this->team);

    $this->patch("{$this->base}/{$hook->id}", ['status' => 'paused'])->assertRedirect($this->base);

    expect($hook->fresh()->status)->toBe(WebhookEndpointStatus::Paused)
        ->and(auditEntry('webhook.paused'))->not->toBeNull();

    $this->patch("{$this->base}/{$hook->id}", ['status' => 'enabled'])->assertRedirect($this->base);

    expect($hook->fresh()->status)->toBe(WebhookEndpointStatus::Enabled)
        ->and(auditEntry('webhook.enabled'))->not->toBeNull();
});

it('brings back an endpoint the system switched off, with a clean failure count', function () {
    $hook = $this->endpoint($this->team);
    $hook->forceFill([
        'status' => WebhookEndpointStatus::Disabled,
        'disabled_reason' => 'consecutive_failures',
        'consecutive_failures' => 80,
        'failing_since' => now()->subDays(6),
        'warned_at' => now()->subDays(4),
    ])->save();

    $this->patch("{$this->base}/{$hook->id}", ['status' => 'enabled'])->assertRedirect($this->base);

    $hook->refresh();

    expect($hook->status)->toBe(WebhookEndpointStatus::Enabled)
        ->and($hook->disabled_reason)->toBeNull()
        ->and($hook->consecutive_failures)->toBe(0)
        ->and($hook->failing_since)->toBeNull()
        ->and($hook->warned_at)->toBeNull();
});

it('does not let a member set the status the system uses', function () {
    $hook = $this->endpoint($this->team);

    $this->patch("{$this->base}/{$hook->id}", ['status' => 'disabled'])->assertSessionHasErrors('status');

    expect($hook->fresh()->status)->toBe(WebhookEndpointStatus::Enabled);
});

it('makes a new secret and shows it once', function () {
    $hook = $this->endpoint($this->team);
    $old = $hook->secret;

    $this->post("{$this->base}/{$hook->id}/secret")->assertRedirect($this->base);

    $hook->refresh();

    expect($hook->secret)->not->toBe($old)->toStartWith('whsec_')
        ->and($hook->previous_secret)->toBe($old)
        ->and($hook->previous_secret_expires_at->equalTo(now()->addHours(24)))->toBeTrue();

    $this->get($this->base)->assertInertia(fn (Assert $page) => $page
        ->where('secret', ['endpointId' => $hook->id, 'secret' => $hook->secret])
        ->where('endpoints.0.previous_secret_expires_at', now()->addHours(24)->toIso8601String()));

    expect(json_encode(auditEntry('webhook.secret_rotated')->changes))->not->toContain('whsec_');
});

it('deletes an endpoint with its deliveries', function () {
    $hook = $this->endpoint($this->team);
    $this->delivery($hook);

    $this->delete("{$this->base}/{$hook->id}")->assertRedirect($this->base);

    expect(WebhookEndpoint::query()->count())->toBe(0)
        ->and(WebhookDelivery::query()->count())->toBe(0)
        ->and(auditEntry('webhook.deleted')->subject_id)->toBe($hook->id);
});

it('cannot reach an endpoint of another workspace through this one', function () {
    [, $otherTeam] = $this->workspace();
    $theirs = $this->endpoint($otherTeam);
    $delivery = $this->delivery($theirs);
    $mine = $this->endpoint($this->team);

    $this->patch("{$this->base}/{$theirs->id}", ['status' => 'paused'])->assertNotFound();
    $this->post("{$this->base}/{$theirs->id}/test")->assertNotFound();
    $this->post("{$this->base}/{$theirs->id}/secret")->assertNotFound();
    $this->delete("{$this->base}/{$theirs->id}")->assertNotFound();
    $this->post("{$this->base}/{$mine->id}/deliveries/{$delivery->id}/resend")->assertNotFound();
    $this->patch("{$this->base}/not-a-uuid", ['status' => 'paused'])->assertNotFound();

    expect($theirs->fresh()->status)->toBe(WebhookEndpointStatus::Enabled);
});

/*
| Test event
*/
it('sends a signed test event right away and logs the answer', function () {
    Http::fake(['hooks.example.org/*' => Http::response('got it', 200)]);
    $hook = $this->endpoint($this->team, ['post.published'], ['url' => 'https://hooks.example.org/in']);

    $this->post("{$this->base}/{$hook->id}/test")->assertRedirect($this->base);

    $delivery = WebhookDelivery::query()->sole();
    $body = json_decode($delivery->payload, true);

    expect($delivery->status)->toBe(WebhookDeliveryStatus::Succeeded)
        ->and($delivery->trigger)->toBe('test')
        ->and($delivery->event_type)->toBe('webhook.test')
        ->and($delivery->response_status)->toBe(200)
        ->and($body)->toMatchArray([
            'id' => $delivery->event_id,
            'type' => 'webhook.test',
            'workspace_id' => $this->team->id,
            'test' => true,
            'data' => ['message' => 'This is a test event from Zenister.'],
        ])
        ->and(auditEntry('webhook.test_sent'))->not->toBeNull();

    Http::assertSent(fn (Request $request) => WebhookSignature::verify(
        $hook->secret,
        $delivery->event_id,
        (int) $request->header('webhook-timestamp')[0],
        $request->body(),
        $request->header('webhook-signature')[0],
    ));
});

it('never retries a failed test and leaves the health of the endpoint alone', function () {
    Http::fake(['*' => Http::response('', 500)]);
    $hook = $this->endpoint($this->team);

    $delivery = app(SendTestWebhook::class)->handle($this->user, $hook);

    expect($delivery->status)->toBe(WebhookDeliveryStatus::Failed)
        ->and($delivery->attempts)->toBe(1)
        ->and($delivery->next_attempt_at)->toBeNull()
        ->and($hook->fresh()->consecutive_failures)->toBe(0)
        ->and($hook->fresh()->failing_since)->toBeNull();

    Queue::assertNothingPushed();
});

it('can test a paused endpoint, and can send a sample of a real event', function () {
    Http::fake(['*' => Http::response('', 200)]);
    $hook = $this->endpoint($this->team);
    $hook->forceFill(['status' => WebhookEndpointStatus::Paused])->save();

    $delivery = app(SendTestWebhook::class)->handle($this->user, $hook, 'post_target.failed');
    $body = json_decode($delivery->payload, true);

    expect($delivery->status)->toBe(WebhookDeliveryStatus::Succeeded)
        ->and($body['type'])->toBe('post_target.failed')
        ->and($body['test'])->toBeTrue()
        ->and($body['data']['post_target'])->toHaveKeys(['id', 'post_id', 'channel_id', 'platform', 'status', 'attempts', 'platform_post_id', 'permalink', 'error'])
        ->and($body['data']['post_target']['error'])->toHaveKeys(['class', 'code', 'message']);

    expect(fn () => app(SendTestWebhook::class)->handle($this->user, $hook, 'post.exploded'))->toThrow(ValidationException::class);
});

it('does not send a test to an address that became private', function () {
    Http::fake();
    $hook = $this->endpoint($this->team, ['*'], ['url' => 'https://hooks.example.org/in']);
    $this->fakeDns(['hooks.example.org' => ['10.0.0.5']]);

    $delivery = app(SendTestWebhook::class)->handle($this->user, $hook);

    Http::assertNothingSent();
    expect($delivery->status)->toBe(WebhookDeliveryStatus::Failed)->and($delivery->error)->toBe('blocked_address');
});

/*
| Resend
*/
it('resends a delivery as a new one with the same event id and the same bytes', function () {
    $hook = $this->endpoint($this->team);
    $original = $this->delivery($hook);
    $original->forceFill(['status' => WebhookDeliveryStatus::Exhausted, 'attempts' => 8, 'next_attempt_at' => null])->save();

    $this->post("{$this->base}/{$hook->id}/deliveries/{$original->id}/resend")->assertRedirect($this->base);

    $copy = WebhookDelivery::query()->whereKeyNot($original->id)->sole();

    expect($copy->event_id)->toBe($original->event_id)
        ->and($copy->payload)->toBe($original->payload)
        ->and($copy->trigger)->toBe('redelivery')
        ->and($copy->status)->toBe(WebhookDeliveryStatus::Pending)
        ->and($copy->attempts)->toBe(0)
        ->and($original->fresh()->status)->toBe(WebhookDeliveryStatus::Exhausted)
        ->and(auditEntry('webhook.redelivered')->changes['event_id'])->toBe($original->event_id);

    Queue::assertPushed(DeliverWebhookJob::class, fn (DeliverWebhookJob $job) => $job->deliveryId === $copy->id);
});

it('does not resend to an endpoint that is paused or disabled', function () {
    $hook = $this->endpoint($this->team);
    $delivery = $this->delivery($hook);
    $hook->forceFill(['status' => WebhookEndpointStatus::Paused])->save();

    expect(fn () => app(RedeliverWebhook::class)->handle($this->user, $delivery->fresh()))->toThrow(InvalidWebhookState::class);

    $this->post("{$this->base}/{$hook->id}/deliveries/{$delivery->id}/resend")->assertSessionHasErrors('webhook');

    expect(WebhookDelivery::query()->count())->toBe(1);
    Queue::assertNothingPushed();
});

it('lets one address be a live and a test endpoint, but not twice the same', function () {
    $create = fn (bool $livemode) => app(CreateWebhookEndpoint::class)->handle($this->user, $this->team, [
        'url' => 'https://hooks.example.com/zenister',
        'events' => ['post.published'],
        'livemode' => $livemode,
    ]);

    $create(true);
    $create(false);

    expect(WebhookEndpoint::query()->where('team_id', $this->team->id)->where('url', 'https://hooks.example.com/zenister')->pluck('livemode')->sort()->values()->all())
        ->toBe([false, true]);

    expect(fn () => $create(false))->toThrow(ValidationException::class);
});
