<?php

use App\Api\PublicId;
use App\Models\Post;
use App\Models\PostTarget;
use App\Posts\PostQuery;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Http;
use Tests\Feature\Api\Support\UsesApi;

uses(UsesApi::class);

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2026-11-18 02:00:00', 'UTC'));
    Http::preventStrayRequests();

    [$this->user, $this->team] = $this->apiWorkspace();
    $this->fakePlatform();
    $this->fakeMedia();
    $this->channel = $this->fakeChannel($this->team, ['name' => 'Ada on X']);
    $this->live = $this->apiKey($this->user, $this->team);
    $this->test = $this->apiKey($this->user, $this->team, live: false);

    $this->body = fn (array $schedule) => [
        'text' => 'A test post',
        'targets' => [['channel_id' => $this->chId($this->channel->id)]],
        'schedule' => $schedule,
    ];
});

it('simulates publishing for a test key: nothing reaches the platform', function () {
    $response = $this->api($this->test, 'POST', 'posts', ($this->body)(['mode' => 'now']))
        ->assertCreated()
        ->assertJsonPath('livemode', false)
        ->assertJsonPath('status', 'published')
        ->assertJsonPath('targets.0.status', 'published')
        ->assertJsonPath('targets.0.published_at', '2026-11-18T02:00:00Z')
        ->assertJsonPath('targets.0.permalink', null)
        ->assertJsonPath('targets.0.error', null);

    $target = PostTarget::query()->sole();

    // The connector was never asked to do anything.
    expect($this->fake->calls)->toBe([])
        ->and($this->fake->refreshes)->toBe(0)
        ->and($response->json('targets.0.platform_post_id'))->toBe("test_{$target->id}")
        ->and($this->channel->fresh()->status->value)->toBe('active');

    Http::assertNothingSent();
});

it('simulates a scheduled test post when its time comes', function () {
    $id = $this->api($this->test, 'POST', 'posts', ($this->body)(['mode' => 'at', 'at' => '2026-11-19T02:00:00Z']))
        ->assertCreated()
        ->assertJsonPath('status', 'scheduled')
        ->json('id');

    $this->travelTo(CarbonImmutable::parse('2026-11-19 02:00:30', 'UTC'));

    expect($this->tick())->toBe(1);

    $this->api($this->test, 'GET', "posts/{$id}")->assertOk()->assertJsonPath('status', 'published')->assertJsonPath('livemode', false);

    expect($this->fake->calls)->toBe([]);
});

it('still checks a test post against the channel, so a test tells the truth', function () {
    $this->api($this->test, 'POST', 'posts', [...($this->body)(['mode' => 'now']), 'text' => str_repeat('x', 300)])
        ->assertUnprocessable()
        ->assertJsonPath('code', 'preflight_failed')
        ->assertJsonPath('issues.0.code', 'text_too_long');

    expect(Post::withTrashed()->count())->toBe(0);
});

it('does not count test posts against the plan\'s posts per month', function () {
    $this->team->forceFill(['limit_overrides' => [...$this->team->limit_overrides, 'posts.monthly' => ['value' => 1]]])->save();
    app()->forgetScopedInstances();

    foreach (range(1, 3) as $ignored) {
        $this->api($this->test, 'POST', 'posts', ($this->body)(['mode' => 'at', 'at' => '2026-11-20T02:00:00Z']))->assertCreated();
    }

    expect($this->postsUsed($this->team))->toBe(0);

    // A real one still counts, and the limit still holds.
    $this->api($this->live, 'POST', 'posts', ($this->body)(['mode' => 'at', 'at' => '2026-11-20T02:00:00Z']))->assertCreated();
    $this->api($this->live, 'POST', 'posts', ($this->body)(['mode' => 'at', 'at' => '2026-11-20T02:00:00Z']))->assertStatus(402);

    expect($this->postsUsed($this->team))->toBe(1);
});

it('keeps test posts and real posts apart', function () {
    $testId = $this->api($this->test, 'POST', 'posts', ($this->body)(['mode' => 'draft']))->assertCreated()->json('id');
    $liveId = $this->api($this->live, 'POST', 'posts', ($this->body)(['mode' => 'draft']))->assertCreated()->assertJsonPath('livemode', true)->json('id');

    expect($this->api($this->test, 'GET', 'posts')->json('data.*.id'))->toBe([$testId])
        ->and($this->api($this->live, 'GET', 'posts')->json('data.*.id'))->toBe([$liveId])
        ->and($this->api($this->test, 'GET', 'post_targets')->json('data.*.post_id'))->toBe([$testId])
        ->and($this->api($this->live, 'GET', 'post_targets')->json('data.*.post_id'))->toBe([$liveId]);

    $testTarget = $this->api($this->test, 'GET', 'post_targets')->json('data.0.id');

    foreach ([
        [$this->live, 'GET', "posts/{$testId}"],
        [$this->live, 'PATCH', "posts/{$testId}", ['text' => 'Now real']],
        [$this->live, 'POST', "posts/{$testId}/publish"],
        [$this->live, 'POST', "posts/{$testId}/duplicate"],
        [$this->live, 'DELETE', "posts/{$testId}"],
        [$this->live, 'PATCH', "post_targets/{$testTarget}", ['text' => 'Now real']],
        [$this->test, 'GET', "posts/{$liveId}"],
        [$this->test, 'POST', "posts/{$liveId}/publish"],
        [$this->test, 'DELETE', "posts/{$liveId}"],
    ] as $call) {
        $this->api($call[0], $call[1], $call[2], $call[3] ?? [])->assertNotFound()->assertJsonPath('code', 'resource_not_found');
    }

    // A copy of a test post is a test post.
    $this->api($this->test, 'POST', "posts/{$testId}/duplicate")->assertCreated()->assertJsonPath('livemode', false);

    expect($this->fake->calls)->toBe([])
        ->and(Post::query()->where('livemode', false)->count())->toBe(2)
        ->and(Post::query()->where('livemode', true)->count())->toBe(1);
});

it('keeps test posts out of the app\'s Plan', function () {
    $this->api($this->test, 'POST', 'posts', ($this->body)(['mode' => 'draft']))->assertCreated();
    $liveId = $this->api($this->live, 'POST', 'posts', ($this->body)(['mode' => 'draft']))->json('id');

    $shown = app(PostQuery::class)->list($this->team, [])->items();

    expect($shown)->toHaveCount(1)
        ->and($shown[0]->id)->toBe(PublicId::uuid(PublicId::POST, $liveId))
        ->and(app(PostQuery::class)->counts($this->team, [])['all'])->toBe(1);

    $this->actingAs($this->user)->getJson('/app/posts')->assertOk()->assertJsonCount(1, 'data');
});

it('reads real channels with a test key', function () {
    $this->api($this->test, 'GET', 'channels')->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.name', 'Ada on X');
    $this->api($this->test, 'GET', 'workspace')->assertOk()->assertJsonPath('credential.livemode', false);
});
