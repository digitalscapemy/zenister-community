<?php

use App\Api\ApiScope;
use App\Api\PublicId;
use App\Enums\TeamRole;
use App\Models\Post;
use App\Models\PostSeries;
use App\Models\PostTarget;
use App\Models\QueueSlot;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Http;
use Tests\Feature\Api\Support\UsesApi;

uses(UsesApi::class);

/*
| Queue slots (docs/API.md 4.8), `schedule.mode: "queue"` and repeating
| posts (4.9) through the public API.
*/

beforeEach(function () {
    // A Wednesday, 10:00 in Kuala Lumpur.
    $this->travelTo(CarbonImmutable::parse('2026-11-18 02:00:00', 'UTC'));
    Http::preventStrayRequests();

    [$this->user, $this->team] = $this->apiWorkspace();
    $this->team->forceFill(['timezone' => 'Asia/Kuala_Lumpur'])->save();
    $this->fakePlatform();
    $this->fakeMedia();
    $this->channel = $this->fakeChannel($this->team, ['name' => 'Ada on X']);
    $this->key = $this->apiKey($this->user, $this->team);
    $this->test = $this->apiKey($this->user, $this->team, live: false);
    $this->slots = "channels/{$this->chId($this->channel->id)}/queue_slots";

    $this->body = fn (array $schedule, array $extra = []) => [
        'text' => 'A queued post',
        'targets' => [['channel_id' => $this->chId($this->channel->id)]],
        'schedule' => $schedule,
        ...$extra,
    ];
});

it('replaces and reads a channel\'s weekly slots', function () {
    $this->api($this->key, 'GET', $this->slots)
        ->assertOk()
        ->assertExactJson(['channel_id' => $this->chId($this->channel->id), 'timezone' => 'Asia/Kuala_Lumpur', 'slots' => [], 'waiting' => 0]);

    $this->api($this->key, 'PUT', $this->slots, ['slots' => [['weekday' => 4, 'time' => '09:00'], ['weekday' => 1, 'time' => '20:30']]])
        ->assertOk()
        ->assertJsonPath('slots', [['weekday' => 1, 'time' => '20:30'], ['weekday' => 4, 'time' => '09:00']]);

    expect(QueueSlot::query()->where('channel_id', $this->channel->id)->count())->toBe(2);

    // Thursday 09:00 +08:00 is the next one after Wednesday 10:00.
    $this->api($this->key, 'GET', "{$this->slots}/next?count=2")
        ->assertOk()
        ->assertJsonPath('data.0', ['at' => '2026-11-19T01:00:00Z', 'local_time' => '2026-11-19T09:00:00+08:00'])
        ->assertJsonPath('data.1.at', '2026-11-23T12:30:00Z');

    $this->api($this->key, 'PUT', $this->slots, ['slots' => []])->assertOk()->assertJsonPath('slots', []);
});

it('refuses slots that are malformed, doubled or unknown, and a channel of another workspace', function () {
    $this->api($this->key, 'PUT', $this->slots, ['slots' => [['weekday' => 8, 'time' => '09:00']]])
        ->assertUnprocessable()->assertJsonPath('errors.0.field', 'slots[0].weekday');

    $this->api($this->key, 'PUT', $this->slots, ['slots' => [['weekday' => 1, 'time' => '9am']]])
        ->assertUnprocessable()->assertJsonPath('errors.0.field', 'slots[0].time');

    $this->api($this->key, 'PUT', $this->slots, ['slots' => [['weekday' => 1, 'time' => '09:00'], ['weekday' => 1, 'time' => '09:00']]])
        ->assertUnprocessable()->assertJsonPath('code', 'validation_failed');

    $this->api($this->key, 'PUT', $this->slots, ['slots' => [], 'active' => true])
        ->assertUnprocessable()->assertJsonPath('errors.0.code', 'unknown_field');

    [, $other] = $this->apiWorkspace();
    $foreign = $this->fakeChannel($other);

    $this->api($this->key, 'GET', "channels/{$this->chId($foreign->id)}/queue_slots")->assertNotFound()->assertJsonPath('code', 'resource_not_found');
    $this->api($this->key, 'PUT', "channels/{$this->chId($foreign->id)}/queue_slots", ['slots' => []])->assertNotFound();

    expect(QueueSlot::query()->count())->toBe(0);
});

it('answers no_queue_slots for the next slots of a channel without any', function () {
    $this->api($this->key, 'GET', "{$this->slots}/next")
        ->assertConflict()
        ->assertJsonPath('code', 'no_queue_slots')
        ->assertJsonPath('channel_ids', [$this->chId($this->channel->id)]);
});

it('needs the scope and a role that may configure channels to change slots', function () {
    // A contributor's key carries the scope, but a contributor may not configure channels.
    $readOnly = $this->apiKey($this->user, $this->team, [ApiScope::ChannelsRead]);

    $this->api($readOnly, 'GET', $this->slots)->assertOk();
    $this->api($readOnly, 'PUT', $this->slots, ['slots' => []])
        ->assertForbidden()->assertJsonPath('code', 'insufficient_scope')->assertJsonPath('required_scope', 'channels:write');

    $editor = $this->apiKey($this->member($this->team, TeamRole::Contributor), $this->team);

    $this->api($editor, 'GET', $this->slots)->assertOk();
    $this->api($editor, 'PUT', $this->slots, ['slots' => [['weekday' => 1, 'time' => '09:00']]])
        ->assertForbidden()->assertJsonPath('code', 'role_forbidden')->assertJsonPath('required_role', 'editor');

    expect(QueueSlot::query()->count())->toBe(0);
});

it('lets a test key read slots but never change them', function () {
    $this->api($this->key, 'PUT', $this->slots, ['slots' => [['weekday' => 4, 'time' => '09:00']]])->assertOk();

    $this->api($this->test, 'GET', $this->slots)->assertOk()->assertJsonCount(1, 'slots');
    $this->api($this->test, 'PUT', $this->slots, ['slots' => []])->assertForbidden()->assertJsonPath('code', 'live_key_required');

    expect(QueueSlot::query()->count())->toBe(1);
});

it('gives a post with mode "queue" the next free slot, and the one after to the next post', function () {
    $this->api($this->key, 'PUT', $this->slots, ['slots' => [['weekday' => 4, 'time' => '09:00'], ['weekday' => 5, 'time' => '09:00']]])->assertOk();

    $this->api($this->key, 'POST', 'posts/validate', ($this->body)(['mode' => 'queue']))
        ->assertOk()
        ->assertJsonPath('valid', true)
        ->assertJsonPath('resolved.targets.0.scheduled_at', '2026-11-19T01:00:00Z');

    expect(Post::query()->count())->toBe(0);

    $this->api($this->key, 'POST', 'posts', ($this->body)(['mode' => 'queue']))
        ->assertCreated()
        ->assertJsonPath('status', 'scheduled')
        ->assertJsonPath('schedule.mode', 'queue')
        ->assertJsonPath('targets.0.scheduled_at', '2026-11-19T01:00:00Z');

    $this->api($this->key, 'POST', 'posts', ($this->body)(['mode' => 'queue']))
        ->assertCreated()
        ->assertJsonPath('targets.0.scheduled_at', '2026-11-20T01:00:00Z');

    $this->api($this->key, 'GET', $this->slots)->assertJsonPath('waiting', 2);

    expect(PostTarget::query()->whereNotNull('slot_at')->count())->toBe(2);
});

it('moves a draft into the queue with PATCH', function () {
    $this->api($this->key, 'PUT', $this->slots, ['slots' => [['weekday' => 4, 'time' => '09:00']]])->assertOk();

    $id = $this->api($this->key, 'POST', 'posts', ($this->body)(['mode' => 'draft']))->assertCreated()->json('id');

    $this->api($this->key, 'PATCH', "posts/{$id}", ['schedule' => ['mode' => 'queue']])
        ->assertOk()
        ->assertJsonPath('status', 'scheduled')
        ->assertJsonPath('targets.0.scheduled_at', '2026-11-19T01:00:00Z');
});

it('refuses mode "queue" without slots and keeps nothing', function () {
    $this->api($this->key, 'POST', 'posts', ($this->body)(['mode' => 'queue']))
        ->assertConflict()
        ->assertJsonPath('code', 'no_queue_slots')
        ->assertJsonPath('channel_ids', [$this->chId($this->channel->id)]);

    $this->api($this->key, 'POST', 'posts/validate', ($this->body)(['mode' => 'queue']))
        ->assertOk()
        ->assertJsonPath('valid', false)
        ->assertJsonPath('issues.0.code', 'no_queue_slots')
        ->assertJsonPath('issues.0.target_index', 0);

    expect(Post::withTrashed()->count())->toBe(0);
});

it('does not let a contributor\'s key queue a post', function () {
    $this->api($this->key, 'PUT', $this->slots, ['slots' => [['weekday' => 4, 'time' => '09:00']]])->assertOk();

    $contributor = $this->apiKey($this->member($this->team, TeamRole::Contributor), $this->team);

    $this->api($contributor, 'POST', 'posts', ($this->body)(['mode' => 'queue']))->assertForbidden()->assertJsonPath('code', 'role_forbidden');

    expect(Post::query()->count())->toBe(0);
});

it('schedules a test post at the next slot without taking the slot from real posts', function () {
    $this->api($this->key, 'PUT', $this->slots, ['slots' => [['weekday' => 4, 'time' => '09:00']]])->assertOk();

    $this->api($this->test, 'POST', 'posts', ($this->body)(['mode' => 'queue']))
        ->assertCreated()
        ->assertJsonPath('livemode', false)
        ->assertJsonPath('schedule.mode', 'queue')
        ->assertJsonPath('targets.0.scheduled_at', '2026-11-19T01:00:00Z');

    // The slot is still free: a real post gets the very same one.
    expect(PostTarget::query()->whereNotNull('slot_at')->count())->toBe(0);

    $this->api($this->key, 'POST', 'posts', ($this->body)(['mode' => 'queue']))
        ->assertCreated()
        ->assertJsonPath('targets.0.scheduled_at', '2026-11-19T01:00:00Z');

    // When its time comes the test post is simulated; only the real one reaches the platform.
    $this->travelTo(CarbonImmutable::parse('2026-11-19 01:00:30', 'UTC'));
    $this->tick();

    expect(count($this->fake->calls))->toBe(1);
});

it('makes a post repeat and reads, changes and ends the series', function () {
    $response = $this->api($this->key, 'POST', 'posts', ($this->body)(['mode' => 'at', 'at' => '2026-11-19T09:00:00+08:00'], [
        'repeat' => ['frequency' => 'weekly', 'weekdays' => [4], 'ends' => ['type' => 'after_count', 'count' => 3]],
    ]))->assertCreated()->assertJsonPath('status', 'scheduled')->assertJsonPath('scheduled_at', '2026-11-19T01:00:00Z');

    $seriesId = $response->json('series_id');
    $series = PostSeries::query()->sole();

    expect($seriesId)->toBe(PublicId::encode(PublicId::SERIES, $series->id))
        ->and(Post::query()->where('series_id', $series->id)->count())->toBe(3);

    $this->api($this->key, 'GET', 'series')
        ->assertOk()
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.id', $seriesId)
        ->assertJsonPath('data.0.status', 'active')
        ->assertJsonPath('data.0.frequency', 'weekly')
        ->assertJsonPath('data.0.weekdays', [4])
        ->assertJsonPath('data.0.time', '09:00')
        ->assertJsonPath('data.0.timezone', 'Asia/Kuala_Lumpur')
        ->assertJsonPath('data.0.ends', ['type' => 'after_count', 'count' => 3, 'at' => null])
        ->assertJsonMissingPath('data.0.can');

    $this->api($this->key, 'GET', "posts?series_id={$seriesId}")->assertOk()->assertJsonCount(3, 'data');

    $this->api($this->key, 'PATCH', "series/{$seriesId}", ['status' => 'paused'])->assertOk()->assertJsonPath('status', 'paused')->assertJsonPath('next_run_at', null);
    $this->api($this->key, 'PATCH', "series/{$seriesId}", ['status' => 'active', 'time' => '10:30'])->assertOk()->assertJsonPath('time', '10:30');

    $this->api($this->key, 'PATCH', "series/{$seriesId}", ['status' => 'ended'])->assertOk()->assertJsonPath('status', 'ended');
    $this->api($this->key, 'PATCH', "series/{$seriesId}", ['status' => 'active'])->assertConflict()->assertJsonPath('code', 'invalid_state');

    $this->api($this->key, 'GET', "series/{$seriesId}")->assertOk()->assertJsonPath('status', 'ended');
    $this->api($this->key, 'GET', 'series?status=active')->assertOk()->assertJsonCount(0, 'data');
});

it('refuses a repeat without mode "at", with an unknown rule, or on PATCH', function () {
    $repeat = ['repeat' => ['frequency' => 'daily']];

    $this->api($this->key, 'POST', 'posts', ($this->body)(['mode' => 'now'], $repeat))
        ->assertUnprocessable()->assertJsonPath('errors.0.field', 'repeat');

    $this->api($this->key, 'POST', 'posts', ($this->body)(['mode' => 'at', 'at' => '2026-11-19T01:00:00Z'], ['repeat' => ['frequency' => 'hourly']]))
        ->assertUnprocessable()->assertJsonPath('errors.0.field', 'repeat.frequency');

    $id = $this->api($this->key, 'POST', 'posts', ($this->body)(['mode' => 'draft']))->assertCreated()->json('id');

    $this->api($this->key, 'PATCH', "posts/{$id}", $repeat)->assertUnprocessable()->assertJsonPath('errors.0.field', 'repeat');

    expect(PostSeries::query()->count())->toBe(0)->and(Post::query()->count())->toBe(1);
});

it('keeps series behind scope, role, workspace and live keys', function () {
    $this->api($this->key, 'POST', 'posts', ($this->body)(['mode' => 'at', 'at' => '2026-11-19T09:00:00+08:00'], ['repeat' => ['frequency' => 'daily', 'ends' => ['type' => 'after_count', 'count' => 2]]]))->assertCreated();
    $id = PublicId::encode(PublicId::SERIES, PostSeries::query()->sole()->id);

    $this->api($this->apiKey($this->user, $this->team, [ApiScope::ChannelsRead]), 'GET', 'series')->assertForbidden()->assertJsonPath('required_scope', 'posts:read');
    $this->api($this->apiKey($this->user, $this->team, [ApiScope::PostsRead]), 'PATCH', "series/{$id}", ['status' => 'paused'])->assertForbidden()->assertJsonPath('required_scope', 'posts:write');

    // A contributor writes drafts; a series schedules.
    $contributor = $this->apiKey($this->member($this->team, TeamRole::Contributor), $this->team);
    $this->api($contributor, 'GET', "series/{$id}")->assertOk();
    $this->api($contributor, 'PATCH', "series/{$id}", ['status' => 'paused'])->assertForbidden()->assertJsonPath('code', 'role_forbidden');

    // A test key reads the series and cannot change it or start one.
    $this->api($this->test, 'GET', "series/{$id}")->assertOk();
    $this->api($this->test, 'PATCH', "series/{$id}", ['status' => 'ended'])->assertForbidden()->assertJsonPath('code', 'live_key_required');
    $this->api($this->test, 'POST', 'posts', ($this->body)(['mode' => 'at', 'at' => '2026-11-20T09:00:00+08:00'], ['repeat' => ['frequency' => 'daily']]))
        ->assertForbidden()->assertJsonPath('code', 'live_key_required');

    [$stranger, $other] = $this->apiWorkspace();
    $this->api($this->apiKey($stranger, $other), 'GET', "series/{$id}")->assertNotFound();
    $this->api($this->apiKey($stranger, $other), 'PATCH', "series/{$id}", ['status' => 'ended'])->assertNotFound();

    expect(PostSeries::query()->sole()->status)->toBe(PostSeries::ACTIVE)
        ->and(Post::query()->where('livemode', false)->count())->toBe(0);
});
