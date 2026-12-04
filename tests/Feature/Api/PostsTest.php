<?php

use App\Actions\Engine\PublishTarget;
use App\Api\PublicId;
use App\Connectors\Exceptions\PermanentError;
use App\Enums\PostStatus;
use App\Enums\PostTargetStatus;
use App\Models\ApiKey;
use App\Models\Post;
use App\Models\PostTarget;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Queue;
use Tests\Feature\Api\Support\UsesApi;

uses(UsesApi::class);

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2026-11-18 02:00:00', 'UTC'));

    [$this->user, $this->team] = $this->apiWorkspace();
    $this->team->forceFill(['timezone' => 'Asia/Kuala_Lumpur'])->save();
    $this->fakePlatform();
    $this->fakeMedia();
    $this->channel = $this->fakeChannel($this->team, ['name' => 'Ada on X', 'handle' => '@ada']);
    $this->second = $this->fakeChannel($this->team, ['name' => 'Brand on X', 'handle' => '@brand']);
    $this->key = $this->apiKey($this->user, $this->team, name: 'Production server');

    $this->body = fn (array $schedule = ['mode' => 'draft'], string $text = 'Hello from the API') => [
        'text' => $text,
        'targets' => [['channel_id' => $this->chId($this->channel->id)]],
        'schedule' => $schedule,
    ];
});

/*
| E17 · POST /posts
*/
it('creates a draft and answers with the whole post', function () {
    $file = $this->media->add($this->team);

    $response = $this->api($this->key, 'POST', 'posts', [
        'text' => 'Hello from the API',
        'media' => [['media_id' => $this->mediaId($file), 'alt_text' => 'A cat']],
        'targets' => [
            ['channel_id' => $this->chId($this->channel->id)],
            ['channel_id' => $this->chId($this->second->id), 'text' => 'Hello from the brand', 'media' => []],
        ],
        'schedule' => ['mode' => 'draft'],
        'metadata' => ['campaign' => 'dec-menu'],
    ])->assertCreated();

    $post = Post::query()->sole();
    $targets = PostTarget::query()->where('post_id', $post->id)->orderBy('created_at')->orderBy('id')->get();
    $key = ApiKey::query()->sole();

    $target = fn (int $index, array $overrides = []) => [
        'id' => $this->targetId($targets[$index]->id),
        'post_id' => $this->postId($post->id),
        'channel_id' => $this->chId($targets[$index]->channel_id),
        'platform' => 'x',
        'post_type' => 'feed',
        'status' => 'draft',
        'text' => null,
        'media' => null,
        'scheduled_at' => null,
        'published_at' => null,
        'options' => [],
        'platform_post_id' => null,
        'permalink' => null,
        'attempts' => 0,
        'next_attempt_at' => null,
        'hold' => null,
        'error' => null,
        'created_at' => '2026-11-18T02:00:00Z',
        'updated_at' => '2026-11-18T02:00:00Z',
        ...$overrides,
    ];

    $response->assertExactJson([
        'id' => $this->postId($post->id),
        'status' => 'draft',
        'text' => 'Hello from the API',
        'media' => [['media_id' => $this->mediaId($file), 'alt_text' => 'A cat']],
        'chain' => [],
        'schedule' => ['mode' => 'draft', 'at' => null],
        'scheduled_at' => null,
        'published_at' => null,
        'targets' => [
            $target(0),
            $target(1, ['text' => 'Hello from the brand', 'media' => []]),
        ],
        'series_id' => null,
        'batch_id' => null,
        'source' => 'api',
        'created_by' => ['type' => 'api_key', 'id' => PublicId::encode(PublicId::API_KEY, $key->id), 'name' => 'Production server'],
        'metadata' => ['campaign' => 'dec-menu'],
        'livemode' => true,
        'created_at' => '2026-11-18T02:00:00Z',
        'updated_at' => '2026-11-18T02:00:00Z',
    ]);

    // Empty objects stay objects.
    expect($response->getContent())->toContain('"options":{}')
        ->and($this->api($this->key, 'POST', 'posts', ($this->body)())->getContent())->toContain('"metadata":{}')
        ->and($post->origin)->toBe('api')
        ->and($post->author_id)->toBe($this->user->id)
        ->and($this->postsUsed($this->team))->toBe(0);
});

it('schedules a post at a time, one reservation per channel', function () {
    $response = $this->api($this->key, 'POST', 'posts', [
        'text' => 'Menu of the week',
        'targets' => [
            ['channel_id' => $this->chId($this->channel->id)],
            ['channel_id' => $this->chId($this->second->id), 'scheduled_at' => '2026-12-02T01:00:00Z'],
        ],
        'schedule' => ['mode' => 'at', 'at' => '2026-12-01T09:00:00+08:00'],
    ])->assertCreated()
        ->assertJsonPath('status', 'scheduled')
        ->assertJsonPath('schedule', ['mode' => 'at', 'at' => '2026-12-01T01:00:00Z'])
        ->assertJsonPath('scheduled_at', '2026-12-01T01:00:00Z')
        ->assertJsonPath('targets.0.status', 'scheduled')
        ->assertJsonPath('targets.0.scheduled_at', '2026-12-01T01:00:00Z')
        ->assertJsonPath('targets.1.scheduled_at', '2026-12-02T01:00:00Z');

    $post = Post::query()->findOrFail($this->uuid(PublicId::POST, $response->json('id')));

    expect($post->status)->toBe(PostStatus::Scheduled)
        ->and($this->postsUsed($this->team, CarbonImmutable::parse('2026-12-01')))->toBe(2)
        ->and(auditEntry('post.scheduled')?->actor_id)->toBe($this->user->id);
});

it('publishes now through the engine', function () {
    Queue::fake();

    $queued = $this->api($this->key, 'POST', 'posts', ($this->body)(['mode' => 'now']))
        ->assertCreated()
        ->assertJsonPath('status', 'scheduled')
        ->assertJsonPath('schedule.mode', 'now');

    Queue::assertCount(1);

    // The worker picks the queued job up.
    $post = Post::query()->findOrFail($this->uuid(PublicId::POST, $queued->json('id')));
    $claimed = $this->target($post);
    app(PublishTarget::class)->handle($claimed->id, (string) $claimed->lease_token);

    $this->api($this->key, 'GET', 'posts/'.$queued->json('id'))->assertOk()
        ->assertJsonPath('status', 'published')
        ->assertJsonPath('published_at', '2026-11-18T02:00:00Z')
        ->assertJsonPath('targets.0.status', 'published')
        ->assertJsonPath('targets.0.permalink', 'https://fake.example/'.$this->target($post)->id);

    expect($this->fake->count('publish'))->toBe(1);
});

it('refuses a post that does not fit a channel, and leaves nothing behind', function () {
    $this->api($this->key, 'POST', 'posts', [
        'text' => str_repeat('x', 300),
        'targets' => [
            ['channel_id' => $this->chId($this->second->id), 'text' => 'Short enough'],
            ['channel_id' => $this->chId($this->channel->id)],
        ],
        'schedule' => ['mode' => 'at', 'at' => '2026-12-01T01:00:00Z'],
    ])->assertUnprocessable()
        ->assertHeader('Content-Type', 'application/problem+json')
        ->assertJsonPath('code', 'preflight_failed')
        ->assertJsonCount(1, 'issues')
        ->assertJsonPath('issues.0', [
            'target_index' => 1,
            'channel_id' => $this->chId($this->channel->id),
            'severity' => 'error',
            'code' => 'text_too_long',
            'field' => 'text',
            'message' => $this->api($this->key, 'POST', 'posts/validate', ['text' => str_repeat('x', 300), 'targets' => [['channel_id' => $this->chId($this->channel->id)]], 'schedule' => ['mode' => 'now']])->json('issues.0.message'),
            'limit' => 280,
            'actual' => 300,
        ]);

    expect(Post::withTrashed()->count())->toBe(0)
        ->and(PostTarget::query()->count())->toBe(0)
        ->and($this->postsUsed($this->team, CarbonImmutable::parse('2026-12-01')))->toBe(0);

    // The same post is fine as a draft: a draft is never checked.
    $this->api($this->key, 'POST', 'posts', ($this->body)(['mode' => 'draft'], str_repeat('x', 300)))->assertCreated();
});

it('refuses a post when the plan\'s posts for the month are used up, and leaves nothing behind', function () {
    $this->team->forceFill(['limit_overrides' => [...$this->team->limit_overrides, 'posts.monthly' => ['value' => 1]]])->save();
    app()->forgetScopedInstances();

    $this->api($this->key, 'POST', 'posts', [
        'text' => 'Two channels',
        'targets' => [['channel_id' => $this->chId($this->channel->id)], ['channel_id' => $this->chId($this->second->id)]],
        'schedule' => ['mode' => 'at', 'at' => '2026-12-01T01:00:00Z'],
    ])->assertStatus(402)
        ->assertJsonPath('code', 'plan_limit_reached')
        ->assertJsonPath('limit', 'posts_per_month');

    expect(Post::withTrashed()->count())->toBe(0)
        ->and($this->postsUsed($this->team, CarbonImmutable::parse('2026-12-01')))->toBe(0);
});

it('needs a channel unless the post is a draft, and takes each channel once', function () {
    $this->api($this->key, 'POST', 'posts', ['text' => 'No channel', 'schedule' => ['mode' => 'now']])
        ->assertUnprocessable()
        ->assertJsonPath('errors.0', ['field' => 'targets', 'code' => 'required', 'message' => 'Pick at least one channel, or save the post as a draft.']);

    $this->api($this->key, 'POST', 'posts', ['text' => 'No channel', 'schedule' => ['mode' => 'draft']])->assertCreated()->assertJsonPath('targets', []);

    $this->api($this->key, 'POST', 'posts', ['text' => 'No schedule', 'targets' => [['channel_id' => $this->chId($this->channel->id)]]])
        ->assertUnprocessable()
        ->assertJsonPath('errors.0.field', 'schedule')
        ->assertJsonPath('errors.0.code', 'required');

    $twice = ['channel_id' => $this->chId($this->channel->id)];

    $this->api($this->key, 'POST', 'posts', ['text' => 'Twice', 'targets' => [$twice, $twice], 'schedule' => ['mode' => 'draft']])
        ->assertUnprocessable()
        ->assertJsonPath('errors.0.field', 'targets[0].channel_id');

    expect(Post::query()->count())->toBe(1);
});

it('refuses references to things that are not in the workspace', function () {
    $gone = $this->fakeChannel($this->team, ['disconnected_at' => now()]);

    foreach ([$this->chId($gone->id), 'ch_nonsense', $this->postId($this->channel->id)] as $channelId) {
        $this->api($this->key, 'POST', 'posts', ['text' => 'Hi', 'targets' => [['channel_id' => $channelId]], 'schedule' => ['mode' => 'draft']])
            ->assertUnprocessable()
            ->assertJsonPath('errors.0', ['field' => 'targets[0].channel_id', 'code' => 'unknown_reference', 'message' => 'Channel does not exist in this workspace.']);
    }

    [, $otherTeam] = $this->apiWorkspace();
    $theirs = $this->media->add($otherTeam);

    $this->api($this->key, 'POST', 'posts', [...($this->body)(), 'media' => [['media_id' => $this->mediaId($theirs)]]])
        ->assertUnprocessable()
        ->assertJsonPath('errors.0.field', 'media[0].media_id')
        ->assertJsonPath('errors.0.code', 'unknown_reference');

    expect(Post::query()->count())->toBe(0);
});

it('answers mode "queue" with no_queue_slots until slots exist, and refuses a "repeat" it does not know', function () {
    $this->api($this->key, 'POST', 'posts', ($this->body)(['mode' => 'queue']))
        ->assertConflict()
        ->assertJsonPath('code', 'no_queue_slots')
        ->assertJsonPath('channel_ids', [$this->chId($this->channel->id)]);

    $this->api($this->key, 'POST', 'posts', [...($this->body)(['mode' => 'at', 'at' => '2026-12-01T01:00:00Z']), 'repeat' => ['every' => 'week']])
        ->assertUnprocessable()
        ->assertJsonPath('errors.0', ['field' => 'repeat.every', 'code' => 'unknown_field', 'message' => 'This field is not known.']);

    expect(Post::query()->count())->toBe(0);
});

it('keeps metadata to twenty short strings', function () {
    $this->api($this->key, 'POST', 'posts', [...($this->body)(), 'metadata' => ['count' => 3]])
        ->assertUnprocessable()->assertJsonPath('errors.0', ['field' => 'metadata.count', 'code' => 'invalid_type', 'message' => 'Metadata values are strings.']);

    $this->api($this->key, 'POST', 'posts', [...($this->body)(), 'metadata' => ['note' => str_repeat('x', 501)]])
        ->assertUnprocessable()->assertJsonPath('errors.0.code', 'too_long');

    $this->api($this->key, 'POST', 'posts', [...($this->body)(), 'metadata' => array_fill_keys(array_map(fn ($n) => "k{$n}", range(1, 21)), 'v')])
        ->assertUnprocessable()->assertJsonPath('errors.0.field', 'metadata')->assertJsonPath('errors.0.code', 'too_many');
});

it('creates a thread', function () {
    $this->api($this->key, 'POST', 'posts', [...($this->body)(['mode' => 'at', 'at' => '2026-12-01T01:00:00Z']), 'chain' => [['text' => 'Second part'], ['text' => 'Third part']]])
        ->assertCreated()
        ->assertJsonPath('chain', [['text' => 'Second part', 'media' => []], ['text' => 'Third part', 'media' => []]]);
});

/*
| E18 · POST /posts/validate
*/
it('checks a post without creating anything', function () {
    $this->api($this->key, 'POST', 'posts/validate', [
        'text' => str_repeat('x', 300),
        'targets' => [
            ['channel_id' => $this->chId($this->channel->id), 'text' => 'Fits'],
            ['channel_id' => $this->chId($this->second->id)],
        ],
        'schedule' => ['mode' => 'at', 'at' => '2026-12-01T01:00:00Z'],
    ])->assertOk()
        ->assertJsonPath('valid', false)
        ->assertJsonCount(1, 'issues')
        ->assertJsonPath('issues.0.target_index', 1)
        ->assertJsonPath('issues.0.channel_id', $this->chId($this->second->id))
        ->assertJsonPath('issues.0.code', 'text_too_long')
        ->assertJsonPath('issues.0.severity', 'error')
        ->assertJsonPath('resolved.targets', [
            ['channel_id' => $this->chId($this->channel->id), 'scheduled_at' => '2026-12-01T01:00:00Z'],
            ['channel_id' => $this->chId($this->second->id), 'scheduled_at' => '2026-12-01T01:00:00Z'],
        ]);

    $this->api($this->key, 'POST', 'posts/validate', ($this->body)(['mode' => 'now']))
        ->assertOk()
        ->assertExactJson([
            'valid' => true,
            'issues' => [],
            'resolved' => ['targets' => [['channel_id' => $this->chId($this->channel->id), 'scheduled_at' => '2026-11-18T02:00:00Z']]],
        ]);

    // A badly formed body is still refused.
    $this->api($this->key, 'POST', 'posts/validate', ['text' => 'No schedule'])->assertUnprocessable()->assertJsonPath('code', 'validation_failed');

    expect(Post::withTrashed()->count())->toBe(0)
        ->and(PostTarget::query()->count())->toBe(0)
        ->and($this->postsUsed($this->team))->toBe(0);
});

/*
| E19, E20 · read
*/
it('lists posts with filters, search and sort', function () {
    $draft = $this->draft($this->user, $this->team, [$this->channel], 'A draft about coffee');
    $this->travel(1)->minutes();
    $soon = $this->scheduled($this->user, $this->team, [$this->channel], '+1 day', 'Scheduled for tomorrow');
    $this->travel(1)->minutes();
    $later = $this->scheduled($this->user, $this->team, [$this->second], '+3 days', 'Scheduled for later');
    $this->travel(1)->minutes();
    $viaApi = $this->api($this->key, 'POST', 'posts', ($this->body)(['mode' => 'draft'], 'Made with the API'))->json('id');

    $texts = fn (string $query) => $this->api($this->key, 'GET', "posts{$query}")->assertOk()->json('data.*.text');

    expect($texts(''))->toBe(['Made with the API', 'Scheduled for later', 'Scheduled for tomorrow', 'A draft about coffee'])
        ->and($texts('?sort=created_at'))->toBe(['A draft about coffee', 'Scheduled for tomorrow', 'Scheduled for later', 'Made with the API'])
        ->and($texts('?sort=-scheduled_at&status=scheduled'))->toBe(['Scheduled for later', 'Scheduled for tomorrow'])
        ->and($texts('?status=draft'))->toBe(['Made with the API', 'A draft about coffee'])
        ->and($texts('?status=draft,scheduled&source=api'))->toBe(['Made with the API'])
        ->and($texts('?source=app'))->toHaveCount(3)
        ->and($texts('?channel_id='.$this->chId($this->second->id)))->toBe(['Scheduled for later'])
        ->and($texts('?channel_id='.$this->chId($this->second->id).','.$this->chId($this->channel->id)))->toHaveCount(4)
        ->and($texts('?channel_id=ch_nothing'))->toBe([])
        ->and($texts('?platform=x'))->toHaveCount(4)
        ->and($texts('?platform=bluesky'))->toBe([])
        ->and($texts('?q=COFFEE'))->toBe(['A draft about coffee'])
        // [from, to): the start is in, the end is out.
        ->and($texts('?from='.urlencode($soon->scheduled_at->format('Y-m-d\TH:i:s\Z')).'&to='.urlencode($later->scheduled_at->format('Y-m-d\TH:i:s\Z'))))->toBe(['Scheduled for tomorrow'])
        ->and($texts('?updated_since='.urlencode(now()->subSeconds(90)->format('Y-m-d\TH:i:s\Z'))))->toBe(['Made with the API', 'Scheduled for later']);

    $this->api($this->key, 'GET', 'posts?status=sent')->assertUnprocessable()->assertJsonPath('errors.0.field', 'status');
    $this->api($this->key, 'GET', 'posts?sort=text')->assertUnprocessable()->assertJsonPath('errors.0.field', 'sort');

    $this->api($this->key, 'GET', "posts/{$viaApi}")->assertOk()->assertJsonPath('text', 'Made with the API')->assertJsonPath('source', 'api');

    $this->api($this->key, 'GET', 'posts/'.$this->postId($draft->id))->assertOk()
        ->assertJsonPath('source', 'app')
        ->assertJsonPath('created_by', ['type' => 'member', 'id' => PublicId::encode(PublicId::MEMBER, $this->user->id), 'name' => $this->user->name]);
});

/*
| E21 · PATCH /posts/{id}
*/
it('changes only what is sent', function () {
    $id = $this->api($this->key, 'POST', 'posts', [...($this->body)(), 'metadata' => ['campaign' => 'a']])->json('id');

    $this->api($this->key, 'PATCH', "posts/{$id}", ['text' => 'New text'])->assertOk()
        ->assertJsonPath('text', 'New text')
        ->assertJsonPath('metadata', ['campaign' => 'a'])
        ->assertJsonCount(1, 'targets');

    $this->api($this->key, 'PATCH', "posts/{$id}", ['metadata' => ['campaign' => 'b', 'owner' => 'ada']])->assertOk()
        ->assertJsonPath('text', 'New text')
        ->assertJsonPath('metadata', ['campaign' => 'b', 'owner' => 'ada']);

    // `targets` replaces the list; a target is known by its channel.
    $this->api($this->key, 'PATCH', "posts/{$id}", ['targets' => [['channel_id' => $this->chId($this->second->id), 'text' => 'Only here']]])->assertOk()
        ->assertJsonCount(1, 'targets')
        ->assertJsonPath('targets.0.channel_id', $this->chId($this->second->id))
        ->assertJsonPath('targets.0.text', 'Only here');

    $this->api($this->key, 'PATCH', "posts/{$id}", ['status' => 'published'])->assertUnprocessable()->assertJsonPath('errors.0.code', 'unknown_field');
});

it('schedules a draft, moves it, and takes it back to draft', function () {
    $id = $this->api($this->key, 'POST', 'posts', ($this->body)())->json('id');

    $this->api($this->key, 'PATCH', "posts/{$id}", ['schedule' => ['mode' => 'at', 'at' => '2026-12-01T01:00:00Z']])->assertOk()
        ->assertJsonPath('status', 'scheduled')
        ->assertJsonPath('scheduled_at', '2026-12-01T01:00:00Z');

    expect($this->postsUsed($this->team, CarbonImmutable::parse('2026-12-01')))->toBe(1);

    $this->api($this->key, 'PATCH', "posts/{$id}", ['text' => 'Moved to January', 'schedule' => ['mode' => 'at', 'at' => '2027-01-05T01:00:00Z']])->assertOk()
        ->assertJsonPath('text', 'Moved to January')
        ->assertJsonPath('targets.0.scheduled_at', '2027-01-05T01:00:00Z');

    expect($this->postsUsed($this->team, CarbonImmutable::parse('2026-12-01')))->toBe(0)
        ->and($this->postsUsed($this->team, CarbonImmutable::parse('2027-01-01')))->toBe(1);

    $this->api($this->key, 'PATCH', "posts/{$id}", ['schedule' => ['mode' => 'draft']])->assertOk()
        ->assertJsonPath('status', 'draft')
        ->assertJsonPath('scheduled_at', null)
        ->assertJsonPath('schedule', ['mode' => 'draft', 'at' => null]);

    expect($this->postsUsed($this->team, CarbonImmutable::parse('2027-01-01')))->toBe(0);
});

it('changes nothing when a patch cannot be scheduled', function () {
    $id = $this->api($this->key, 'POST', 'posts', ($this->body)())->json('id');

    $this->api($this->key, 'PATCH', "posts/{$id}", ['text' => str_repeat('x', 300), 'schedule' => ['mode' => 'at', 'at' => '2026-12-01T01:00:00Z']])
        ->assertUnprocessable()
        ->assertJsonPath('code', 'preflight_failed')
        ->assertJsonPath('issues.0.code', 'text_too_long');

    $this->api($this->key, 'GET', "posts/{$id}")->assertOk()->assertJsonPath('text', 'Hello from the API')->assertJsonPath('status', 'draft');
});

it('refuses to change a post that went out', function () {
    $post = $this->scheduled($this->user, $this->team, [$this->channel]);
    $this->makeDue($post);
    $this->tick();

    $this->api($this->key, 'PATCH', 'posts/'.$this->postId($post->id), ['text' => 'Too late'])
        ->assertConflict()
        ->assertJsonPath('code', 'invalid_state')
        ->assertJsonPath('current_status', 'published')
        ->assertJsonPath('allowed_statuses', ['draft', 'scheduled', 'partial', 'failed']);

    expect($post->fresh()->body)->toBe('Hello world');
});

/*
| E22 · DELETE, E23 · publish, E24 · retry, E25 · duplicate
*/
it('deletes a post and gives its place in the month back', function () {
    $post = $this->scheduled($this->user, $this->team, [$this->channel]);
    $path = 'posts/'.$this->postId($post->id);

    expect($this->postsUsed($this->team))->toBe(1);

    $response = $this->api($this->key, 'DELETE', $path)->assertNoContent();

    expect($response->getContent())->toBe('')
        ->and($post->fresh()->trashed())->toBeTrue()
        ->and($this->postsUsed($this->team))->toBe(0)
        ->and(auditEntry('post.deleted')?->actor_id)->toBe($this->user->id);

    $this->api($this->key, 'GET', $path)->assertNotFound();
    $this->api($this->key, 'DELETE', $path)->assertNotFound()->assertJsonPath('code', 'resource_not_found');
    $this->api($this->key, 'GET', 'posts')->assertOk()->assertJsonCount(0, 'data');
});

it('publishes a draft or a scheduled post now', function () {
    $post = $this->scheduled($this->user, $this->team, [$this->channel], '+2 days');
    $path = 'posts/'.$this->postId($post->id);

    $this->api($this->key, 'POST', "{$path}/publish")->assertOk()
        ->assertJsonPath('status', 'published')
        ->assertJsonPath('targets.0.platform_post_id', 'ext-'.$this->target($post)->id.'-0');

    $this->api($this->key, 'POST', "{$path}/publish")
        ->assertConflict()
        ->assertJsonPath('code', 'invalid_state')
        ->assertJsonPath('current_status', 'published')
        ->assertJsonPath('allowed_statuses', ['draft', 'scheduled']);

    $this->api($this->key, 'POST', "{$path}/publish", ['force' => true])->assertUnprocessable()->assertJsonPath('errors.0.code', 'unknown_field');

    expect($this->fake->count('publish'))->toBe(1);
});

it('retries the failed targets of a post and leaves the ones that went out', function () {
    $this->fake->on('publish', new PermanentError('X rejected this post.'));

    $post = $this->scheduled($this->user, $this->team, [$this->channel, $this->second]);
    $this->makeDue($post);
    $this->tick();

    $path = 'posts/'.$this->postId($post->id);
    $failed = PostTarget::query()->where('post_id', $post->id)->where('status', 'failed')->sole();
    $published = PostTarget::query()->where('post_id', $post->id)->where('status', 'published')->sole();

    $shown = collect($this->api($this->key, 'GET', $path)->assertOk()->assertJsonPath('status', 'partial')->json('targets'))
        ->firstWhere('id', $this->targetId($failed->id));

    expect($shown['status'])->toBe('failed')
        ->and($shown['error']['class'])->toBe('user_error')
        ->and($shown['error']['code'])->toBe('content_rejected')
        ->and($shown['error']['message'])->toBe('X rejected this post.')
        ->and($shown['error']['action_url'])->toBeNull()
        ->and($shown['error']['occurred_at'])->toBe('2026-11-18T02:00:00Z');

    $this->api($this->key, 'POST', "{$path}/retry", ['target_ids' => [$this->targetId($published->id)]])
        ->assertConflict()->assertJsonPath('code', 'invalid_state')->assertJsonPath('allowed_statuses', ['failed']);

    $this->api($this->key, 'POST', "{$path}/retry", ['target_ids' => ['pt_nothing']])
        ->assertUnprocessable()->assertJsonPath('errors.0', ['field' => 'target_ids[0]', 'code' => 'unknown_reference', 'message' => 'This post has no such target.']);

    $this->api($this->key, 'POST', "{$path}/retry")->assertOk()->assertJsonPath('status', 'published');

    expect($failed->fresh()->status)->toBe(PostTargetStatus::Published)
        ->and($published->fresh()->external_id)->toBe($published->external_id)
        ->and($this->fake->count('publish'))->toBe(3);

    $this->api($this->key, 'POST', "{$path}/retry")
        ->assertConflict()
        ->assertJsonPath('code', 'invalid_state')
        ->assertJsonPath('current_status', 'published')
        ->assertJsonPath('allowed_statuses', ['partial', 'failed']);
});

it('does not retry while the channel still needs a reconnect', function () {
    $this->fake->on('publish', new PermanentError('X rejected this post.'));
    $post = $this->scheduled($this->user, $this->team, [$this->channel]);
    $this->makeDue($post);
    $this->tick();

    $this->channel->markReconnectRequired('token_revoked');

    $this->api($this->key, 'POST', 'posts/'.$this->postId($post->id).'/retry')
        ->assertConflict()
        ->assertHeader('Content-Type', 'application/problem+json')
        ->assertJsonPath('code', 'channel_reconnect_required')
        ->assertJsonPath('channel_id', $this->chId($this->channel->id));
});

it('duplicates a post as a new draft of the key', function () {
    $post = $this->scheduled($this->user, $this->team, [$this->channel], '+1 day', 'Copy me');

    $copy = $this->api($this->key, 'POST', 'posts/'.$this->postId($post->id).'/duplicate')->assertCreated()
        ->assertJsonPath('status', 'draft')
        ->assertJsonPath('text', 'Copy me')
        ->assertJsonPath('scheduled_at', null)
        ->assertJsonPath('source', 'api')
        ->assertJsonPath('created_by.type', 'api_key')
        ->assertJsonPath('targets.0.channel_id', $this->chId($this->channel->id))
        ->assertJsonPath('targets.0.status', 'draft');

    expect($copy->json('id'))->not->toBe($this->postId($post->id))
        ->and(Post::query()->count())->toBe(2)
        ->and($post->fresh()->status)->toBe(PostStatus::Scheduled);
});
