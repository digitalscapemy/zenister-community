<?php

use App\Api\ApiScope;
use App\Api\PublicId;
use App\Enums\TeamRole;
use App\Models\BatchImport;
use App\Models\BatchRow;
use App\Models\Post;
use App\Models\WebhookDelivery;
use App\Models\WebhookEndpoint;
use App\Support\SafeHttp;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Http;
use Tests\Feature\Api\Support\UsesApi;

uses(UsesApi::class);

/*
| Batches (docs/API.md 4.7) and webhook endpoints (4.14) through the
| public API.
*/

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2026-11-18 02:00:00', 'UTC'));
    // No real DNS: every host is a public address.
    SafeHttp::resolveUsing(fn (string $host) => ['93.184.216.34']);

    [$this->user, $this->team] = $this->apiWorkspace();
    $this->team->forceFill(['timezone' => 'Asia/Kuala_Lumpur'])->save();
    $this->fakePlatform();
    $this->fakeMedia();
    $this->channel = $this->fakeChannel($this->team, ['name' => 'Ada on X']);
    $this->key = $this->apiKey($this->user, $this->team);
    $this->test = $this->apiKey($this->user, $this->team, live: false);

    $this->rows = fn () => [
        'name' => 'December',
        'channel_ids' => [$this->chId($this->channel->id)],
        'rows' => [
            ['text' => 'First post', 'scheduled_at' => '2026-12-01T09:00:00+08:00'],
            ['text' => 'Second post', 'date' => '2026-12-02', 'time' => '10:30'],
            ['text' => str_repeat('x', 400), 'scheduled_at' => '2026-12-03T01:00:00Z'],
        ],
    ];
});

afterEach(fn () => SafeHttp::resolveUsing(null));

/*
| Batches
*/
it('writes a batch, checks every row and creates no post', function () {
    $response = $this->api($this->key, 'POST', 'batches', ($this->rows)())
        ->assertCreated()
        ->assertJsonPath('name', 'December')
        ->assertJsonPath('status', 'ready')
        ->assertJsonPath('timezone', 'Asia/Kuala_Lumpur')
        ->assertJsonPath('default_channel_ids', [$this->chId($this->channel->id)])
        ->assertJsonPath('counts.total', 3)
        ->assertJsonPath('counts.valid', 2)
        ->assertJsonPath('counts.invalid', 1)
        ->assertJsonPath('import.added', 3);

    $id = $response->json('id');

    expect(Post::query()->count())->toBe(0)
        ->and($this->uuid(PublicId::BATCH, $id))->toBe(BatchImport::query()->sole()->id);

    $this->api($this->key, 'GET', "batches/{$id}")->assertOk()->assertJsonPath('counts.valid', 2);
    $this->api($this->key, 'GET', 'batches')->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $id);

    // A time with a zone is kept as the day and time in the batch's timezone.
    $this->api($this->key, 'GET', "batches/{$id}/rows?limit=2")
        ->assertOk()
        ->assertJsonCount(2, 'data')
        ->assertJsonPath('data.0.row', 1)
        ->assertJsonPath('data.0.status', 'valid')
        ->assertJsonPath('data.0.date', '2026-12-01')
        ->assertJsonPath('data.0.time', '09:00')
        ->assertJsonPath('data.0.scheduled_at', '2026-12-01T01:00:00Z')
        ->assertJsonPath('data.1.scheduled_at', '2026-12-02T02:30:00Z')
        ->assertJsonPath('data.0.post_id', null);

    $this->api($this->key, 'GET', "batches/{$id}/rows?status=invalid")
        ->assertOk()
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.row', 3)
        ->assertJsonPath('data.0.issues.0.code', 'text_too_long')
        ->assertJsonPath('data.0.issues.0.channel_id', $this->chId($this->channel->id))
        ->assertJsonPath('next_cursor', null);
});

it('pages through the rows of a batch with a cursor', function () {
    $id = $this->api($this->key, 'POST', 'batches', ($this->rows)())->assertCreated()->json('id');

    $first = $this->api($this->key, 'GET', "batches/{$id}/rows?limit=2")->assertOk();
    $cursor = $first->json('next_cursor');

    expect($cursor)->toBeString();

    $this->api($this->key, 'GET', "batches/{$id}/rows?limit=2&cursor=".urlencode($cursor))
        ->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.row', 3)->assertJsonPath('next_cursor', null);

    $this->api($this->key, 'GET', "batches/{$id}/rows?limit=2&status=valid&cursor=".urlencode($cursor))
        ->assertStatus(400)->assertJsonPath('code', 'invalid_cursor');
});

it('reads a CSV and schedules the rows that are ready', function () {
    $id = $this->api($this->key, 'POST', 'batches', [
        'channel_ids' => [$this->chId($this->channel->id)],
        'csv' => "text,date,time\nFrom a file,2026-12-05,09:00\nNo time,,\n",
    ])->assertCreated()->assertJsonPath('source', 'csv')->assertJsonPath('counts.total', 2)->json('id');

    // The queue runs in line here: the rows become posts before the answer.
    $this->api($this->key, 'POST', "batches/{$id}/schedule")->assertOk();

    $post = Post::query()->sole();

    expect($post->origin)->toBe('batch')
        ->and($post->scheduled_at?->toIso8601String())->toBe('2026-12-05T01:00:00+00:00');

    $this->api($this->key, 'GET', "posts?batch_id={$id}")
        ->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.batch_id', $id)->assertJsonPath('data.0.source', 'batch');

    $this->api($this->key, 'GET', "batches/{$id}/rows?status=scheduled")
        ->assertOk()->assertJsonPath('data.0.post_id', $this->postId($post->id));

    $this->api($this->key, 'DELETE', "batches/{$id}")->assertNoContent();

    expect(BatchImport::query()->count())->toBe(0)->and(Post::query()->count())->toBe(1);
});

it('refuses a batch that is malformed', function () {
    $this->api($this->key, 'POST', 'batches', ['name' => 'Nothing'])->assertUnprocessable()->assertJsonPath('errors.0.code', 'required');

    $this->api($this->key, 'POST', 'batches', ['rows' => [['text' => 'a']], 'csv' => 'text'])
        ->assertUnprocessable()->assertJsonPath('errors.0.code', 'mutually_exclusive');

    $this->api($this->key, 'POST', 'batches', ['rows' => [['text' => 'a', 'when' => 'soon']]])
        ->assertUnprocessable()->assertJsonPath('errors.0', ['field' => 'rows[0].when', 'code' => 'unknown_field', 'message' => 'This field is not known.']);

    $this->api($this->key, 'POST', 'batches', ['rows' => [['text' => 'a', 'scheduled_at' => '2026-12-01 09:00']]])
        ->assertUnprocessable()->assertJsonPath('errors.0', ['field' => 'rows[0].scheduled_at', 'code' => 'invalid_timestamp', 'message' => 'Send the time as ISO-8601 with a Z or an offset, for example 2026-12-01T09:00:00+08:00.']);

    $this->api($this->key, 'POST', 'batches', ['rows' => [['text' => 'a', 'channel_ids' => ['ch_nope']]]])
        ->assertUnprocessable()->assertJsonPath('errors.0.field', 'rows[0].channel_ids[0]');

    expect(BatchImport::query()->count())->toBe(0);
});

it('keeps batches behind scope, role, workspace and live keys', function () {
    $id = $this->api($this->key, 'POST', 'batches', ($this->rows)())->assertCreated()->json('id');

    $this->api($this->apiKey($this->user, $this->team, [ApiScope::ChannelsRead]), 'GET', 'batches')->assertForbidden()->assertJsonPath('required_scope', 'posts:read');
    $this->api($this->apiKey($this->user, $this->team, [ApiScope::PostsRead]), 'POST', 'batches', ($this->rows)())->assertForbidden()->assertJsonPath('required_scope', 'posts:write');
    $this->api($this->apiKey($this->user, $this->team, [ApiScope::PostsRead]), 'POST', "batches/{$id}/schedule")->assertForbidden()->assertJsonPath('code', 'insufficient_scope');

    // A viewer may not write drafts, so not batches either.
    $this->api($this->apiKey($this->member($this->team, TeamRole::Viewer), $this->team), 'GET', 'batches')->assertForbidden()->assertJsonPath('code', 'role_forbidden');

    // A contributor writes their own batch, does not see the owner's, and cannot schedule.
    $contributor = $this->apiKey($this->member($this->team, TeamRole::Contributor), $this->team);
    $own = $this->api($contributor, 'POST', 'batches', ($this->rows)())->assertCreated()->json('id');

    $this->api($contributor, 'GET', 'batches')->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $own);
    $this->api($contributor, 'GET', "batches/{$id}")->assertNotFound();
    $this->api($contributor, 'POST', "batches/{$own}/schedule")->assertForbidden()->assertJsonPath('code', 'role_forbidden');

    // A test key reads batches; it cannot write, schedule or delete one.
    $this->api($this->test, 'GET', "batches/{$id}")->assertOk();
    $this->api($this->test, 'POST', 'batches', ($this->rows)())->assertForbidden()->assertJsonPath('code', 'live_key_required');
    $this->api($this->test, 'POST', "batches/{$id}/schedule")->assertForbidden()->assertJsonPath('code', 'live_key_required');
    $this->api($this->test, 'DELETE', "batches/{$id}")->assertForbidden()->assertJsonPath('code', 'live_key_required');

    [$stranger, $other] = $this->apiWorkspace();
    $this->api($this->apiKey($stranger, $other), 'GET', "batches/{$id}")->assertNotFound();
    $this->api($this->apiKey($stranger, $other), 'POST', "batches/{$id}/schedule")->assertNotFound();

    expect(Post::query()->count())->toBe(0)->and(BatchImport::query()->count())->toBe(2)->and(BatchRow::query()->count())->toBe(6);
});

/*
| Webhook endpoints
*/
it('creates an endpoint, shows its secret once, and changes, rotates and deletes it', function () {
    $response = $this->api($this->key, 'POST', 'webhooks', [
        'url' => 'https://hooks.example.com/zenister',
        'events' => ['post.published', 'post.failed'],
        'description' => 'Production',
        'channel_ids' => [$this->chId($this->channel->id)],
    ])->assertCreated()
        ->assertJsonPath('status', 'enabled')
        ->assertJsonPath('events', ['post.published', 'post.failed'])
        ->assertJsonPath('channel_ids', [$this->chId($this->channel->id)])
        ->assertJsonPath('description', 'Production');

    $id = $response->json('id');
    $secret = $response->json('secret');

    expect($secret)->toStartWith('whsec_')
        ->and($this->uuid(PublicId::WEBHOOK, $id))->toBe(WebhookEndpoint::query()->sole()->id);

    $this->api($this->key, 'GET', "webhooks/{$id}")->assertOk()->assertJsonMissingPath('secret')->assertJsonPath('url', 'https://hooks.example.com/zenister');
    $this->api($this->key, 'GET', 'webhooks')->assertOk()->assertJsonCount(1, 'data')->assertJsonMissingPath('data.0.secret');

    $this->api($this->key, 'PATCH', "webhooks/{$id}", ['status' => 'paused', 'events' => ['*'], 'channel_ids' => null])
        ->assertOk()->assertJsonPath('status', 'paused')->assertJsonPath('events', ['*'])->assertJsonPath('channel_ids', null)->assertJsonMissingPath('secret');

    $this->api($this->key, 'GET', 'webhooks?status=enabled')->assertOk()->assertJsonCount(0, 'data');

    $rotated = $this->api($this->key, 'PATCH', "webhooks/{$id}", ['rotate_secret' => true])->assertOk();

    expect($rotated->json('secret'))->toStartWith('whsec_')->not->toBe($secret)
        ->and($rotated->json('previous_secret_expires_at'))->toBe('2026-11-19T02:00:00Z');

    $this->api($this->key, 'DELETE', "webhooks/{$id}")->assertNoContent();
    $this->api($this->key, 'GET', "webhooks/{$id}")->assertNotFound();
});

it('refuses an endpoint that is not a public https address, is taken, or names an unknown event', function () {
    $body = ['url' => 'https://hooks.example.com/zenister', 'events' => ['post.published']];

    $this->api($this->key, 'POST', 'webhooks', $body)->assertCreated();
    $this->api($this->key, 'POST', 'webhooks', $body)->assertUnprocessable()->assertJsonPath('errors.0.field', 'url');
    $this->api($this->key, 'POST', 'webhooks', [...$body, 'url' => 'http://127.0.0.1/hook'])->assertUnprocessable()->assertJsonPath('errors.0.field', 'url');
    $this->api($this->key, 'POST', 'webhooks', [...$body, 'url' => 'https://other.example.com/h', 'events' => ['post.exploded']])->assertUnprocessable()->assertJsonPath('errors.0.field', 'events');
    $this->api($this->key, 'POST', 'webhooks', [...$body, 'url' => 'https://other.example.com/h', 'secret' => 'mine'])->assertUnprocessable()->assertJsonPath('errors.0.code', 'unknown_field');

    expect(WebhookEndpoint::query()->count())->toBe(1);
});

it('sends a test event, lists deliveries and sends one again', function () {
    Http::fake(['hooks.example.com/*' => Http::response('ok', 200)]);

    $id = $this->api($this->key, 'POST', 'webhooks', ['url' => 'https://hooks.example.com/zenister', 'events' => ['*']])->assertCreated()->json('id');

    $delivery = $this->api($this->key, 'POST', "webhooks/{$id}/test")
        ->assertOk()
        ->assertJsonPath('event_type', 'webhook.test')
        ->assertJsonPath('status', 'succeeded')
        ->assertJsonPath('response_status', 200)
        ->assertJsonPath('webhook_id', $id)
        ->json('id');

    Http::assertSentCount(1);

    $this->api($this->key, 'GET', "webhooks/{$id}/deliveries?status=succeeded&event_type=webhook.test")
        ->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $delivery);

    $this->api($this->key, 'GET', "webhooks/{$id}/deliveries?status=failed")->assertOk()->assertJsonCount(0, 'data');

    $this->api($this->key, 'POST', "webhooks/{$id}/deliveries/{$delivery}/redeliver")
        ->assertCreated()->assertJsonPath('trigger', 'redelivery')->assertJsonPath('event_type', 'webhook.test');

    $this->api($this->key, 'PATCH', "webhooks/{$id}", ['status' => 'paused'])->assertOk();
    $this->api($this->key, 'POST', "webhooks/{$id}/deliveries/{$delivery}/redeliver")->assertConflict()->assertJsonPath('code', 'invalid_state');

    expect(WebhookDelivery::query()->count())->toBe(2);
});

it('keeps webhooks behind scope, role, workspace and live keys', function () {
    Http::preventStrayRequests();

    $body = ['url' => 'https://hooks.example.com/zenister', 'events' => ['post.published']];
    $id = $this->api($this->key, 'POST', 'webhooks', $body)->assertCreated()->json('id');

    $this->api($this->apiKey($this->user, $this->team, [ApiScope::PostsRead]), 'GET', 'webhooks')->assertForbidden()->assertJsonPath('required_scope', 'webhooks:read');
    $this->api($this->apiKey($this->user, $this->team, [ApiScope::WebhooksRead]), 'PATCH', "webhooks/{$id}", ['status' => 'paused'])->assertForbidden()->assertJsonPath('required_scope', 'webhooks:write');

    // An editor's key carries the scopes, but only admins and owners manage webhooks.
    $editor = $this->apiKey($this->member($this->team, TeamRole::Editor), $this->team);

    foreach ([['POST', 'webhooks', [...$body, 'url' => 'https://b.example.com/h']], ['PATCH', "webhooks/{$id}", ['status' => 'paused']], ['DELETE', "webhooks/{$id}", []], ['POST', "webhooks/{$id}/test", []]] as [$method, $path, $data]) {
        $this->api($editor, $method, $path, $data)->assertForbidden()->assertJsonPath('code', 'role_forbidden');
    }

    // A test key reads endpoints; it never changes one, and never makes Zenister call an address.
    $this->api($this->test, 'GET', "webhooks/{$id}")->assertOk();

    foreach ([['POST', 'webhooks', [...$body, 'url' => 'https://c.example.com/h']], ['PATCH', "webhooks/{$id}", ['rotate_secret' => true]], ['DELETE', "webhooks/{$id}", []], ['POST', "webhooks/{$id}/test", []]] as [$method, $path, $data]) {
        $this->api($this->test, $method, $path, $data)->assertForbidden()->assertJsonPath('code', 'live_key_required');
    }

    [$stranger, $other] = $this->apiWorkspace();
    $this->api($this->apiKey($stranger, $other), 'GET', "webhooks/{$id}")->assertNotFound();
    $this->api($this->apiKey($stranger, $other), 'DELETE', "webhooks/{$id}")->assertNotFound();

    $endpoint = WebhookEndpoint::query()->sole();

    expect($endpoint->status->value)->toBe('enabled')->and($endpoint->previous_secret)->toBeNull();

    Http::assertNothingSent();
});
