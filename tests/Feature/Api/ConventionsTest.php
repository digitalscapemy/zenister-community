<?php

use App\Api\ApiScope;
use App\Api\PublicId;
use App\Entitlements\Entitlements;
use App\Entitlements\Limit;
use App\Models\AuditLog;
use App\Models\Post;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Feature\Api\Support\UsesApi;

uses(UsesApi::class);

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2026-11-18 02:00:00', 'UTC'));

    [$this->user, $this->team] = $this->apiWorkspace();
    $this->fakePlatform();
    $this->fakeMedia();
    $this->channel = $this->fakeChannel($this->team, ['name' => 'Ada on X']);
    $this->key = $this->apiKey($this->user, $this->team);

    $this->draftBody = fn (string $text = 'Hello') => [
        'text' => $text,
        'targets' => [['channel_id' => $this->chId($this->channel->id)]],
        'schedule' => ['mode' => 'draft'],
    ];
});

/*
| Errors (docs/API.md 1.10) and request IDs (1.1)
*/
it('answers every error as a problem document with a stable code and the request ID', function () {
    $id = $this->postId((string) Str::uuid7());

    $response = $this->api($this->key, 'GET', "posts/{$id}")
        ->assertNotFound()
        ->assertHeader('Content-Type', 'application/problem+json');

    $requestId = $response->headers->get('Request-Id');

    expect($requestId)->toStartWith('req_');

    $response->assertExactJson([
        'type' => 'https://zenister.ai/problems/resource_not_found',
        'title' => 'Resource not found',
        'status' => 404,
        'detail' => 'No post with this ID exists in this workspace.',
        'instance' => "urn:zenister:request:{$requestId}",
        'code' => 'resource_not_found',
        'request_id' => $requestId,
        'resource' => 'post',
        'id' => $id,
    ]);
});

it('gives every response its own request ID', function () {
    $first = $this->api($this->key, 'GET', 'workspace')->assertOk()->headers->get('Request-Id');
    $second = $this->api($this->key, 'GET', 'workspace')->assertOk()->headers->get('Request-Id');

    expect($first)->toStartWith('req_')->and($second)->toStartWith('req_')->not->toBe($first);
});

it('writes the request ID into the audit log', function () {
    $post = $this->scheduled($this->user, $this->team, [$this->channel]);

    $response = $this->api($this->key, 'DELETE', 'posts/'.$this->postId($post->id))->assertNoContent();

    expect(AuditLog::query()->where('action', 'post.deleted')->sole()->request_id)->toBe($response->headers->get('Request-Id'));
});

it('answers an unknown path, a wrong method and an ID of the wrong kind in the same format', function () {
    $this->api($this->key, 'GET', 'nothing/here')
        ->assertNotFound()
        ->assertHeader('Content-Type', 'application/problem+json')
        ->assertJsonPath('code', 'route_not_found');

    $response = $this->api($this->key, 'PUT', 'workspace')
        ->assertStatus(405)
        ->assertHeader('Content-Type', 'application/problem+json')
        ->assertJsonPath('code', 'method_not_allowed');

    expect($response->json('allowed_methods'))->toContain('GET')
        ->and($response->json('request_id'))->toStartWith('req_');

    foreach (['not-an-id', $this->chId($this->channel->id), 'post_'.str_repeat('z', 26), (string) Str::uuid7()] as $id) {
        $this->api($this->key, 'GET', "posts/{$id}")->assertNotFound()->assertJsonPath('code', 'resource_not_found')->assertJsonPath('resource', 'post');
    }
});

it('refuses a body that is not JSON, not an object, or too large', function () {
    $headers = ['HTTP_AUTHORIZATION' => "Bearer {$this->key}"];

    $this->call('POST', '/api/v1/posts', [], [], [], [...$headers, 'CONTENT_TYPE' => 'application/json'], '{"text": ')
        ->assertStatus(400)
        ->assertHeader('Content-Type', 'application/problem+json')
        ->assertJsonPath('code', 'invalid_json');

    $this->call('POST', '/api/v1/posts', [], [], [], [...$headers, 'CONTENT_TYPE' => 'application/json'], '["a", "b"]')
        ->assertStatus(400)
        ->assertJsonPath('code', 'invalid_json');

    $this->call('POST', '/api/v1/posts', [], [], [], [...$headers, 'CONTENT_TYPE' => 'text/plain'], 'text=hello')
        ->assertStatus(415)
        ->assertJsonPath('code', 'unsupported_media_type');

    $this->call('POST', '/api/v1/posts', [], [], [], [...$headers, 'CONTENT_TYPE' => 'application/json'], json_encode(['text' => str_repeat('x', 1024 * 1024 + 1)]))
        ->assertStatus(413)
        ->assertJsonPath('code', 'payload_too_large')
        ->assertJsonPath('max_bytes', 1024 * 1024);

    expect(Post::query()->count())->toBe(0);
});

it('refuses fields it does not know, in the body and in the query', function () {
    $this->api($this->key, 'POST', 'posts', [...($this->draftBody)(), 'txet' => 'typo', 'targets' => [['channel_id' => $this->chId($this->channel->id), 'colour' => 'red']]])
        ->assertUnprocessable()
        ->assertJsonPath('code', 'validation_failed')
        ->assertJsonPath('detail', '2 fields are invalid.')
        ->assertJsonPath('errors', [
            ['field' => 'targets[0].colour', 'code' => 'unknown_field', 'message' => 'This field is not known.'],
            ['field' => 'txet', 'code' => 'unknown_field', 'message' => 'This field is not known.'],
        ]);

    $this->api($this->key, 'GET', 'posts?page=2')
        ->assertUnprocessable()
        ->assertJsonPath('errors.0.field', 'page')
        ->assertJsonPath('errors.0.code', 'unknown_field');

    $this->api($this->key, 'GET', 'workspace?expand=plan')->assertUnprocessable()->assertJsonPath('errors.0.code', 'unknown_field');

    expect(Post::query()->count())->toBe(0);
});

it('names each invalid field with a code', function () {
    $response = $this->api($this->key, 'POST', 'posts', [
        'text' => 123,
        'targets' => [['text' => 'No channel']],
        'schedule' => ['mode' => 'someday'],
    ])->assertUnprocessable()->assertJsonPath('code', 'validation_failed');

    expect(collect($response->json('errors'))->pluck('code', 'field')->all())->toEqual([
        'text' => 'invalid_type',
        'targets[0].channel_id' => 'required',
        'schedule.mode' => 'invalid_value',
    ]);
});

/*
| Times (docs/API.md 1.5)
*/
it('writes every time in UTC with a Z, and refuses a time without a zone or in the past', function () {
    $body = ($this->draftBody)();

    $this->api($this->key, 'POST', 'posts', [...$body, 'schedule' => ['mode' => 'at', 'at' => '2026-12-01T09:00:00+08:00']])
        ->assertCreated()
        ->assertJsonPath('scheduled_at', '2026-12-01T01:00:00Z')
        ->assertJsonPath('schedule', ['mode' => 'at', 'at' => '2026-12-01T01:00:00Z'])
        ->assertJsonPath('targets.0.scheduled_at', '2026-12-01T01:00:00Z')
        ->assertJsonPath('created_at', '2026-11-18T02:00:00Z');

    $this->api($this->key, 'POST', 'posts', [...$body, 'schedule' => ['mode' => 'at', 'at' => '2026-12-01T09:00:00']])
        ->assertUnprocessable()
        ->assertJsonPath('errors.0', ['field' => 'schedule.at', 'code' => 'invalid_timestamp', 'message' => 'Send the time as ISO-8601 with a Z or an offset, for example 2026-12-01T09:00:00+08:00.']);

    $this->api($this->key, 'POST', 'posts', [...$body, 'schedule' => ['mode' => 'at', 'at' => '2026-11-01T09:00:00Z']])
        ->assertUnprocessable()
        ->assertJsonPath('errors.0.field', 'schedule.at')
        ->assertJsonPath('errors.0.code', 'in_the_past');

    $this->api($this->key, 'POST', 'posts', [...$body, 'schedule' => ['mode' => 'at']])
        ->assertUnprocessable()
        ->assertJsonPath('errors.0.code', 'required');

    $this->api($this->key, 'GET', 'posts?from=2026-12-01')->assertUnprocessable()->assertJsonPath('errors.0.code', 'invalid_timestamp');

    expect(Post::query()->count())->toBe(1);
});

/*
| Pagination (docs/API.md 1.6)
*/
it('pages every list with limit and an opaque cursor, without repeating or skipping', function () {
    foreach (range(1, 7) as $number) {
        $this->travel(1)->seconds();
        $this->draft($this->user, $this->team, [$this->channel], "Post {$number}");
    }

    $first = $this->api($this->key, 'GET', 'posts?limit=3')->assertOk()->assertJsonCount(3, 'data');

    expect(array_keys($first->json()))->toBe(['data', 'next_cursor'])
        ->and($first->json('data.*.text'))->toBe(['Post 7', 'Post 6', 'Post 5'])
        ->and($first->json('next_cursor'))->toBeString();

    $second = $this->api($this->key, 'GET', 'posts?limit=3&cursor='.$first->json('next_cursor'))->assertOk();
    $third = $this->api($this->key, 'GET', 'posts?limit=3&cursor='.$second->json('next_cursor'))->assertOk();

    expect($second->json('data.*.text'))->toBe(['Post 4', 'Post 3', 'Post 2'])
        ->and($third->json('data.*.text'))->toBe(['Post 1'])
        ->and($third->json('next_cursor'))->toBeNull();

    // A page that ends exactly at the last row has no next page.
    $this->api($this->key, 'GET', 'posts?limit=7')->assertOk()->assertJsonCount(7, 'data')->assertJsonPath('next_cursor', null);
});

it('keeps its place when rows are added while paging, and breaks ties by ID', function () {
    // Five posts written in the same second: only the ID tells them apart.
    foreach (range(1, 5) as $number) {
        $this->draft($this->user, $this->team, [$this->channel], "Post {$number}");
    }

    $all = $this->api($this->key, 'GET', 'posts?sort=created_at')->json('data.*.id');
    $first = $this->api($this->key, 'GET', 'posts?sort=created_at&limit=2')->assertOk();

    $this->travel(1)->minutes();
    $this->draft($this->user, $this->team, [$this->channel], 'Written while paging');

    $second = $this->api($this->key, 'GET', 'posts?sort=created_at&limit=2&cursor='.$first->json('next_cursor'))->assertOk();
    $third = $this->api($this->key, 'GET', 'posts?sort=created_at&limit=2&cursor='.$second->json('next_cursor'))->assertOk();

    expect([...$first->json('data.*.id'), ...$second->json('data.*.id'), ...$third->json('data.*.id')])
        ->toBe([...$all, $third->json('data.1.id')])
        ->and($third->json('data.1.text'))->toBe('Written while paging');
});

it('puts rows without a sort value last, in both directions', function () {
    $this->draft($this->user, $this->team, [$this->channel], 'Draft');
    $this->scheduled($this->user, $this->team, [$this->channel], '+2 hours', 'Later');
    $this->scheduled($this->user, $this->team, [$this->channel], '+1 hour', 'Sooner');

    foreach (['scheduled_at' => ['Sooner', 'Later', 'Draft'], '-scheduled_at' => ['Later', 'Sooner', 'Draft']] as $sort => $expected) {
        $texts = [];
        $cursor = null;

        do {
            $page = $this->api($this->key, 'GET', "posts?sort={$sort}&limit=1".($cursor === null ? '' : "&cursor={$cursor}"))->assertOk();
            $texts = [...$texts, ...$page->json('data.*.text')];
            $cursor = $page->json('next_cursor');
        } while ($cursor !== null);

        expect($texts)->toBe($expected);
    }
});

it('refuses a limit outside 1 to 100 instead of cutting it', function (string $limit) {
    $this->api($this->key, 'GET', "posts?limit={$limit}")
        ->assertUnprocessable()
        ->assertJsonPath('code', 'validation_failed')
        ->assertJsonPath('errors.0.field', 'limit');
})->with(['0', '101', 'ten']);

it('refuses a cursor that is damaged, expired, or from another list', function () {
    foreach (range(1, 3) as $number) {
        $this->draft($this->user, $this->team, [$this->channel], "Post {$number}");
    }

    $cursor = $this->api($this->key, 'GET', 'posts?limit=1')->json('next_cursor');

    $invalid = fn (string $path) => $this->api($this->key, 'GET', $path)
        ->assertStatus(400)
        ->assertHeader('Content-Type', 'application/problem+json')
        ->assertJsonPath('code', 'invalid_cursor');

    $invalid('posts?limit=1&cursor=garbage');
    $invalid('posts?limit=1&cursor='.substr($cursor, 0, -3).'abc');
    // Other filters, another sort, another list.
    $invalid("posts?limit=1&status=draft&cursor={$cursor}");
    $invalid("posts?limit=1&sort=created_at&cursor={$cursor}");
    $invalid("post_targets?limit=1&cursor={$cursor}");

    $this->api($this->key, 'GET', "posts?limit=1&cursor={$cursor}")->assertOk();

    $this->travel(25)->hours();
    $invalid("posts?limit=1&cursor={$cursor}");
});

/*
| Idempotency (docs/API.md 1.8)
*/
it('plays the first response again for the same key and body', function () {
    $headers = ['Idempotency-Key' => 'order-42'];

    $first = $this->api($this->key, 'POST', 'posts', ($this->draftBody)(), $headers)->assertCreated();

    expect($first->headers->has('Idempotent-Replayed'))->toBeFalse();

    $second = $this->api($this->key, 'POST', 'posts', ($this->draftBody)(), $headers)
        ->assertCreated()
        ->assertHeader('Idempotent-Replayed', 'true');

    expect($second->json())->toBe($first->json())
        ->and(Post::query()->count())->toBe(1);

    // Without the header nothing is deduplicated.
    $this->api($this->key, 'POST', 'posts', ($this->draftBody)())->assertCreated();
    expect(Post::query()->count())->toBe(2);
});

it('refuses the same key with another body', function () {
    $headers = ['Idempotency-Key' => 'order-42'];

    $this->api($this->key, 'POST', 'posts', ($this->draftBody)('One'), $headers)->assertCreated();

    $this->api($this->key, 'POST', 'posts', ($this->draftBody)('Two'), $headers)
        ->assertConflict()
        ->assertHeader('Content-Type', 'application/problem+json')
        ->assertJsonPath('code', 'idempotency_key_reused');

    expect(Post::query()->count())->toBe(1);
});

it('keeps an idempotency key to its workspace, method and path', function () {
    $headers = ['Idempotency-Key' => 'same-key'];

    [$other, $otherTeam] = $this->apiWorkspace();
    $otherChannel = $this->fakeChannel($otherTeam);

    $mine = $this->api($this->key, 'POST', 'posts', ($this->draftBody)(), $headers)->assertCreated();

    $theirs = $this->api($this->apiKey($other, $otherTeam), 'POST', 'posts', [
        'text' => 'Hello',
        'targets' => [['channel_id' => $this->chId($otherChannel->id)]],
        'schedule' => ['mode' => 'draft'],
    ], $headers)->assertCreated();

    expect($theirs->headers->has('Idempotent-Replayed'))->toBeFalse()
        ->and($theirs->json('id'))->not->toBe($mine->json('id'));

    // Another path with the same key is another request.
    $copy = $this->api($this->key, 'POST', 'posts/'.$mine->json('id').'/duplicate', [], $headers)->assertCreated();
    expect($copy->headers->has('Idempotent-Replayed'))->toBeFalse();

    $this->api($this->key, 'POST', 'posts/'.$mine->json('id').'/duplicate', [], $headers)
        ->assertCreated()
        ->assertHeader('Idempotent-Replayed', 'true')
        ->assertJsonPath('id', $copy->json('id'));
});

it('never plays a response to a key that could not have made the request', function () {
    $headers = ['Idempotency-Key' => 'shared'];

    $created = $this->api($this->key, 'POST', 'posts', ($this->draftBody)(), $headers)->assertCreated();

    // Same workspace, same request, but this key may not write posts.
    $this->api($this->apiKey($this->user, $this->team, [ApiScope::PostsRead]), 'POST', 'posts', ($this->draftBody)(), $headers)
        ->assertForbidden()
        ->assertJsonPath('code', 'insufficient_scope');

    // A test key has its own memory: it makes its own (test) post.
    $test = $this->api($this->apiKey($this->user, $this->team, live: false), 'POST', 'posts', ($this->draftBody)(), $headers)
        ->assertCreated()
        ->assertJsonPath('livemode', false);

    expect($test->headers->has('Idempotent-Replayed'))->toBeFalse()
        ->and($test->json('id'))->not->toBe($created->json('id'));
});

it('lets go of an idempotency key when the request fails, so the retry really runs', function () {
    $headers = ['Idempotency-Key' => 'retry-me'];
    $body = [...($this->draftBody)(), 'schedule' => ['mode' => 'at', 'at' => '2026-12-01T01:00:00Z']];

    $this->channel->markReconnectRequired('token_revoked');

    $this->api($this->key, 'POST', 'posts', $body, $headers)->assertUnprocessable()->assertJsonPath('code', 'preflight_failed');

    expect(DB::table('api_idempotency_keys')->count())->toBe(0);

    $this->channel->forceFill(['status' => 'active'])->save();

    $created = $this->api($this->key, 'POST', 'posts', $body, $headers)->assertCreated();
    expect($created->headers->has('Idempotent-Replayed'))->toBeFalse();

    $this->api($this->key, 'POST', 'posts', $body, $headers)->assertCreated()->assertHeader('Idempotent-Replayed', 'true');
});

it('answers a request that is still running with a conflict and Retry-After', function () {
    $body = ($this->draftBody)();

    DB::table('api_idempotency_keys')->insert([
        'team_id' => $this->team->id,
        'livemode' => true,
        'key' => 'slow-one',
        'method' => 'POST',
        'path' => 'api/v1/posts',
        'request_hash' => hash('sha256', (string) json_encode($body)),
        'locked_until' => now()->addMinute(),
        'expires_at' => now()->addDay(),
        'created_at' => now(),
    ]);

    $this->api($this->key, 'POST', 'posts', $body, ['Idempotency-Key' => 'slow-one'])
        ->assertConflict()
        ->assertHeader('Retry-After', '1')
        ->assertJsonPath('code', 'idempotency_in_progress');

    // The first request died: once its lock has run out the retry takes over.
    $this->travel(2)->minutes();

    $this->api($this->key, 'POST', 'posts', $body, ['Idempotency-Key' => 'slow-one'])->assertCreated();

    expect(Post::query()->count())->toBe(1);
});

it('forgets an idempotency key after 24 hours and ignores it on PATCH and DELETE', function () {
    $headers = ['Idempotency-Key' => 'yesterday'];

    $first = $this->api($this->key, 'POST', 'posts', ($this->draftBody)(), $headers)->assertCreated();

    $this->api($this->key, 'PATCH', 'posts/'.$first->json('id'), ['text' => 'Changed'], $headers)->assertOk()->assertJsonPath('text', 'Changed');
    $this->api($this->key, 'PATCH', 'posts/'.$first->json('id'), ['text' => 'Changed again'], $headers)->assertOk()->assertJsonPath('text', 'Changed again');

    $this->travel(25)->hours();

    $again = $this->api($this->key, 'POST', 'posts', ($this->draftBody)(), $headers)->assertCreated();

    expect($again->headers->has('Idempotent-Replayed'))->toBeFalse()
        ->and($again->json('id'))->not->toBe($first->json('id'));

    $this->api($this->key, 'POST', 'posts', ($this->draftBody)(), ['Idempotency-Key' => str_repeat('k', 256)])
        ->assertUnprocessable()
        ->assertJsonPath('errors.0.field', 'Idempotency-Key');
});

/*
| Rate limits and quota (docs/API.md 1.9)
*/
it('says where the rate limit stands on every response', function () {
    config(['api.rate_limits.standard' => 3]);

    $this->api($this->key, 'GET', 'workspace')
        ->assertOk()
        ->assertHeader('RateLimit-Limit', '3')
        ->assertHeader('RateLimit-Remaining', '2')
        ->assertHeader('RateLimit-Reset', '60');

    // Errors count, and carry the headers too.
    $this->api($this->key, 'GET', 'posts/nope')->assertNotFound()->assertHeader('RateLimit-Remaining', '1');
    $this->api($this->key, 'GET', 'workspace')->assertOk()->assertHeader('RateLimit-Remaining', '0');

    $this->api($this->key, 'GET', 'workspace')
        ->assertStatus(429)
        ->assertHeader('Content-Type', 'application/problem+json')
        ->assertHeader('Retry-After', '60')
        ->assertHeader('RateLimit-Limit', '3')
        ->assertHeader('RateLimit-Remaining', '0')
        ->assertJsonPath('code', 'rate_limited')
        ->assertJsonPath('bucket', 'standard');

    $this->travel(61)->seconds();

    $this->api($this->key, 'GET', 'workspace')->assertOk()->assertHeader('RateLimit-Remaining', '2');
});

it('shares the rate limit between the keys of a workspace, not between workspaces', function () {
    config(['api.rate_limits.standard' => 2]);

    [$other, $otherTeam] = $this->apiWorkspace();

    $this->api($this->key, 'GET', 'workspace')->assertOk();
    $this->api($this->apiKey($this->user, $this->team), 'GET', 'workspace')->assertOk()->assertHeader('RateLimit-Remaining', '0');
    $this->api($this->key, 'GET', 'workspace')->assertStatus(429);

    $this->api($this->apiKey($other, $otherTeam), 'GET', 'workspace')->assertOk()->assertHeader('RateLimit-Remaining', '1');
});

it('counts calls against the plan\'s monthly allowance', function () {
    $this->allowApi($this->team, calls: 2);

    $this->api($this->key, 'GET', 'workspace')->assertOk();
    $this->api($this->key, 'GET', 'usage')->assertOk()->assertJsonPath('limits.api_calls_per_month', ['used' => 2, 'allowed' => 2]);

    $this->api($this->key, 'GET', 'workspace')
        ->assertStatus(429)
        ->assertHeader('Content-Type', 'application/problem+json')
        ->assertJsonPath('code', 'api_quota_exceeded')
        ->assertJsonPath('resets_at', '2026-12-01T00:00:00Z')
        ->assertJsonPath('used', 2)
        ->assertJsonPath('allowed', 2);

    app()->forgetScopedInstances();
    expect(app(Entitlements::class)->for($this->team)->used(Limit::ApiCallsMonthly))->toBe(2);

    // A new month, a new allowance.
    $this->travelTo(CarbonImmutable::parse('2026-12-01 00:00:05', 'UTC'));
    app()->forgetScopedInstances();

    $this->api($this->key, 'GET', 'workspace')->assertOk();
});

/*
| IDs (docs/API.md 1.4)
*/
it('shows records under prefixed IDs that go both ways', function () {
    $uuid = (string) Str::uuid7();
    $public = PublicId::encode(PublicId::POST, $uuid);

    expect($public)->toMatch('/^post_[0-9a-hjkmnp-tv-z]{26}$/')
        ->and(PublicId::uuid(PublicId::POST, $public))->toBe($uuid)
        ->and(PublicId::uuid(PublicId::CHANNEL, $public))->toBeNull()
        ->and(PublicId::uuid(PublicId::POST, 'post_'.strtoupper(substr((string) $public, 5))))->toBeNull()
        ->and(PublicId::uuid(PublicId::POST, null))->toBeNull()
        ->and(PublicId::encode(PublicId::WORKSPACE, 1234))->toBe('ws_16j')
        ->and(PublicId::int(PublicId::WORKSPACE, 'ws_16j'))->toBe(1234)
        ->and(PublicId::encode(PublicId::MEMBER, null))->toBeNull();

    $post = $this->draft($this->user, $this->team, [$this->channel]);

    $this->api($this->key, 'GET', 'posts/'.$this->postId($post->id))
        ->assertOk()
        ->assertJsonPath('id', $this->postId($post->id))
        ->assertJsonPath('targets.0.channel_id', $this->chId($this->channel->id))
        ->assertJsonPath('targets.0.post_id', $this->postId($post->id))
        ->assertJsonPath('created_by.id', PublicId::encode(PublicId::MEMBER, $this->user->id));
});
