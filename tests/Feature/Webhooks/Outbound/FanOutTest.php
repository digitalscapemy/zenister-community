<?php

use App\Actions\Channels\DisconnectChannel;
use App\Actions\Channels\SaveConnectedAccount;
use App\Actions\Posts\ReschedulePost;
use App\Actions\Posts\SchedulePost;
use App\Connectors\Exceptions\PermanentError;
use App\Connectors\Runtime\ChannelProfile;
use App\Connectors\Runtime\ConnectedAccount;
use App\Connectors\Runtime\StepResult;
use App\Connectors\Runtime\TokenSet;
use App\Enums\WebhookDeliveryStatus;
use App\Jobs\DeliverWebhookJob;
use App\Models\WebhookDelivery;
use App\Support\SafeHttp;
use App\Webhooks\WebhookEvents;
use App\Webhooks\WebhookEventType;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Tests\Feature\Webhooks\Outbound\SendsWebhooks;

uses(SendsWebhooks::class);

beforeEach(function () {
    $this->freezeSecond();
    [$this->user, $this->team] = $this->workspace();
    $this->setUpWebhooks($this->team);
    // Fan-out is what is looked at here; the sending has its own tests.
    Queue::fake([DeliverWebhookJob::class]);
});

afterEach(fn () => SafeHttp::resolveUsing(null));

/**
 * The decoded body of a delivery.
 */
function sentBody(WebhookDelivery $delivery): array
{
    return json_decode($delivery->payload, true, 512, JSON_THROW_ON_ERROR);
}

/*
| Who gets an event
*/
it('sends an event only to the endpoints of the same workspace that asked for it', function () {
    [, $otherTeam] = $this->workspace();
    $this->withApiAccess($otherTeam);

    $wanted = $this->endpoint($this->team, ['post.published', 'post.failed']);
    $everything = $this->endpoint($this->team, ['*']);
    $otherEvents = $this->endpoint($this->team, ['channel.connected']);
    $otherWorkspace = $this->endpoint($otherTeam, ['*']);

    $eventId = $this->emit($this->team, WebhookEventType::PostPublished);

    expect($eventId)->toStartWith('evt_')
        ->and($this->deliveriesOf($wanted))->toHaveCount(1)
        ->and($this->deliveriesOf($everything))->toHaveCount(1)
        ->and($this->deliveriesOf($otherEvents))->toBeEmpty()
        ->and($this->deliveriesOf($otherWorkspace))->toBeEmpty();

    Queue::assertPushed(DeliverWebhookJob::class, 2);
    Queue::assertPushedOn('default', DeliverWebhookJob::class);
});

it('gives every endpoint the same event id and the same bytes', function () {
    $first = $this->endpoint($this->team);
    $second = $this->endpoint($this->team);

    $eventId = $this->emit($this->team);

    [$a] = $this->deliveriesOf($first);
    [$b] = $this->deliveriesOf($second);

    expect($a->event_id)->toBe($eventId)
        ->and($b->event_id)->toBe($eventId)
        ->and($a->payload)->toBe($b->payload)
        ->and($a->status)->toBe(WebhookDeliveryStatus::Pending)
        ->and($a->attempts)->toBe(0)
        ->and($a->trigger)->toBe(WebhookDelivery::TRIGGER_EVENT)
        ->and($a->next_attempt_at->equalTo(now()))->toBeTrue()
        ->and(sentBody($a))->toMatchArray([
            'id' => $eventId,
            'type' => 'post.published',
            'workspace_id' => $this->team->id,
            'livemode' => true,
            'test' => false,
            'data' => ['hello' => 'world'],
        ]);
});

it('does not queue events for an endpoint that is paused or disabled', function () {
    $paused = $this->endpoint($this->team)->forceFill(['status' => 'paused']);
    $paused->save();
    $disabled = $this->endpoint($this->team)->forceFill(['status' => 'disabled', 'disabled_reason' => 'gone']);
    $disabled->save();

    expect($this->emit($this->team))->toBeNull()
        ->and(WebhookDelivery::query()->count())->toBe(0);

    Queue::assertNothingPushed();
});

it('respects the channel filter of an endpoint', function () {
    $channel = $this->fakeChannel($this->team);
    $other = $this->fakeChannel($this->team);

    $filtered = $this->endpoint($this->team, ['*'], ['channel_ids' => [$channel->id]]);
    $all = $this->endpoint($this->team);

    $this->emit($this->team, WebhookEventType::PostTargetPublished, [$other->id]);

    expect($this->deliveriesOf($filtered))->toBeEmpty()->and($this->deliveriesOf($all))->toHaveCount(1);

    $this->emit($this->team, WebhookEventType::PostTargetPublished, [$other->id, $channel->id]);

    expect($this->deliveriesOf($filtered))->toHaveCount(1)->and($this->deliveriesOf($all))->toHaveCount(2);
});

it('stays quiet for a workspace whose plan has no API access', function () {
    $this->endpoint($this->team);
    $this->withApiAccess($this->team, false);

    expect($this->emit($this->team))->toBeNull()->and(WebhookDelivery::query()->count())->toBe(0);
});

it('does not build the data when no endpoint wants the event', function () {
    $this->endpoint($this->team, ['channel.connected']);

    $built = false;

    app(WebhookEvents::class)->emit($this->team->id, WebhookEventType::PostPublished, function () use (&$built) {
        $built = true;

        return ['post' => []];
    });

    expect($built)->toBeFalse();
});

it('never lets a failure reach the code that announced the event', function () {
    $this->endpoint($this->team);

    $result = DB::transaction(function () {
        $eventId = app(WebhookEvents::class)->emit($this->team->id, WebhookEventType::PostPublished, fn () => throw new RuntimeException('boom'));

        // The caller's own work goes on, in the same transaction.
        $this->team->forceFill(['name' => 'Still saved'])->save();

        return $eventId;
    });

    expect($result)->toBeNull()
        ->and($this->team->fresh()->name)->toBe('Still saved')
        ->and(WebhookDelivery::query()->count())->toBe(0);
});

it('knows all 21 events and which of them are sent today', function () {
    $live = array_values(array_map(fn ($type) => $type->value, array_filter(WebhookEventType::cases(), fn ($type) => $type->isLive())));

    expect(WebhookEventType::cases())->toHaveCount(21)
        ->and($live)->toBe([
            'post.scheduled', 'post.published', 'post.partial', 'post.failed',
            'post_target.published', 'post_target.failed',
            'channel.connected', 'channel.reconnect_required', 'channel.disconnected',
            'media.ready', 'media.failed',
            'batch.completed',
            'thread.created', 'thread.updated', 'message.received', 'message.failed',
            'insights.synced',
            'flow_run.succeeded', 'flow_run.failed',
            'usage.limit_reached',
            'webhook.test',
        ])
        ->and(WebhookEventType::subscribable())->toHaveCount(20)->not->toContain('webhook.test')
        ->and(collect(WebhookEventType::catalog())->firstWhere('name', 'message.received'))->toMatchArray(['group' => 'Inbox', 'live' => true])
        ->and(collect(WebhookEventType::catalog())->firstWhere('name', 'insights.synced'))->toMatchArray(['group' => 'Insights', 'live' => true]);
});

/*
| Posts: wired to the events the publishing engine raises
*/
it('announces a scheduled post, and again when it is moved', function () {
    $this->fakePlatform();
    $this->fakeMedia();
    $channel = $this->fakeChannel($this->team, ['name' => 'Ada on X']);
    $endpoint = $this->endpoint($this->team, ['post.scheduled']);

    $post = $this->scheduled($this->user, $this->team, [$channel], '+1 hour', 'Hello world');

    $deliveries = $this->deliveriesOf($endpoint);

    expect($deliveries)->toHaveCount(1);

    $body = sentBody($deliveries[0]);

    expect($body['type'])->toBe('post.scheduled')
        ->and($body['data']['post'])->toMatchArray([
            'id' => $post->id,
            'status' => 'scheduled',
            'text' => 'Hello world',
            'scheduled_at' => now()->addHour()->utc()->format('Y-m-d\TH:i:s\Z'),
            'published_at' => null,
        ])
        ->and($body['data']['post']['targets'])->toHaveCount(1)
        ->and($body['data']['post']['targets'][0])->toMatchArray([
            'post_id' => $post->id,
            'channel_id' => $channel->id,
            'platform' => 'x',
            'status' => 'scheduled',
            'permalink' => null,
            'error' => null,
        ]);

    app(ReschedulePost::class)->handle($this->user, $post, CarbonImmutable::now()->addHours(3)->toIso8601String());

    expect($this->deliveriesOf($endpoint))->toHaveCount(2);
});

it('does not announce "publish now" as a schedule', function () {
    $this->fakePlatform();
    $this->fakeMedia();
    $channel = $this->fakeChannel($this->team);
    $endpoint = $this->endpoint($this->team, ['post.scheduled']);
    Queue::fake();

    app(SchedulePost::class)->handle($this->user, $this->draft($this->user, $this->team, [$channel]));

    expect($this->deliveriesOf($endpoint))->toBeEmpty();
});

it('announces a published target and the published post, once each', function () {
    $this->fakePlatform();
    $this->fakeMedia();
    $channel = $this->fakeChannel($this->team);
    $endpoint = $this->endpoint($this->team, ['post.published', 'post.partial', 'post.failed', 'post_target.published', 'post_target.failed']);

    $post = $this->scheduled($this->user, $this->team, [$channel]);
    $this->makeDue($post);
    $this->fake->on('publish', StepResult::published('ext-1', 'https://fake.example/ext-1'));
    $this->tick();

    $types = array_map(fn (WebhookDelivery $delivery) => $delivery->event_type, $this->deliveriesOf($endpoint));
    sort($types);

    expect($types)->toBe(['post.published', 'post_target.published']);

    $target = sentBody($this->deliveriesOf($endpoint, 'post_target.published')[0])['data']['post_target'];
    $whole = sentBody($this->deliveriesOf($endpoint, 'post.published')[0])['data']['post'];

    expect($target)->toMatchArray([
        'id' => $this->target($post)->id,
        'post_id' => $post->id,
        'channel_id' => $channel->id,
        'status' => 'published',
        'platform_post_id' => 'ext-1',
        'permalink' => 'https://fake.example/ext-1',
        'error' => null,
    ])
        ->and($whole['status'])->toBe('published')
        ->and($whole['published_at'])->not->toBeNull()
        ->and($whole['targets'][0]['permalink'])->toBe('https://fake.example/ext-1');
});

it('announces a failed target with its error, and the post as partial', function () {
    $this->fakePlatform();
    $this->fakeMedia();
    $channel = $this->fakeChannel($this->team);
    $second = $this->fakeChannel($this->team, ['name' => 'Second']);
    $endpoint = $this->endpoint($this->team);

    $post = $this->scheduled($this->user, $this->team, [$channel, $second]);
    $this->makeDue($post);
    $this->fake->on('publish', StepResult::published('ok-1', 'https://fake.example/ok-1'), new PermanentError('X refused the request.', 'duplicate_content', 403));
    $this->tick();

    expect($this->deliveriesOf($endpoint, 'post_target.published'))->toHaveCount(1)
        ->and($this->deliveriesOf($endpoint, 'post_target.failed'))->toHaveCount(1)
        ->and($this->deliveriesOf($endpoint, 'post.partial'))->toHaveCount(1)
        ->and($this->deliveriesOf($endpoint, 'post.published'))->toBeEmpty()
        ->and($this->deliveriesOf($endpoint, 'post.failed'))->toBeEmpty();

    $failed = sentBody($this->deliveriesOf($endpoint, 'post_target.failed')[0])['data']['post_target'];

    expect($failed['status'])->toBe('failed')
        ->and($failed['error'])->toMatchArray(['class' => 'user_error', 'code' => 'duplicate_content', 'message' => 'X refused the request.'])
        ->and(sentBody($this->deliveriesOf($endpoint, 'post.partial')[0])['data']['post']['status'])->toBe('partial');
});

/*
| Channels
*/
it('announces a channel that was connected, and a reconnect as one', function () {
    $this->fakePlatform();
    $endpoint = $this->endpoint($this->team, ['channel.connected']);

    $account = new ConnectedAccount(
        new ChannelProfile('1234567890', 'Ada on X', '@ada'),
        new TokenSet(accessToken: 'x-access', refreshToken: 'x-refresh', expiresAt: CarbonImmutable::now()->addYear(), refreshable: true),
    );

    $channel = app(SaveConnectedAccount::class)->handle($this->team, $this->user, 'x', null, $account);
    app(SaveConnectedAccount::class)->handle($this->team, $this->user, 'x', null, $account, $channel->id);

    [$first, $again] = $this->deliveriesOf($endpoint);

    expect(sentBody($first)['data'])->toMatchArray(['connect_link_id' => null, 'reconnected' => false])
        ->and(sentBody($first)['data']['channel'])->toMatchArray([
            'id' => $channel->id,
            'platform' => 'x',
            'name' => 'Ada on X',
            'handle' => '@ada',
            'status' => 'active',
            'sets' => [],
        ])
        ->and(sentBody($again)['data']['reconnected'])->toBeTrue();
});

it('announces a channel that needs a reconnect, once per incident', function () {
    $this->fakePlatform();
    $channel = $this->fakeChannel($this->team, ['name' => 'Ada on X']);
    $endpoint = $this->endpoint($this->team, ['channel.reconnect_required']);

    $channel->markReconnectRequired('token_revoked', 'The token was revoked.');
    $channel->markReconnectRequired('token_revoked', 'The token was revoked.');

    $deliveries = $this->deliveriesOf($endpoint);

    expect($deliveries)->toHaveCount(1)
        ->and(sentBody($deliveries[0])['data'])->toMatchArray([
            'reason' => 'token_revoked',
            'reconnect_url' => route('channels', ['workspace' => $this->team->slug]),
        ])
        ->and(sentBody($deliveries[0])['data']['channel'])->toMatchArray(['id' => $channel->id, 'status' => 'reconnect_required']);
});

it('announces a channel that a member disconnected', function () {
    $this->fakePlatform();
    $channel = $this->fakeChannel($this->team);
    $endpoint = $this->endpoint($this->team, ['channel.disconnected']);

    $this->actingAs($this->user);
    app(DisconnectChannel::class)->handle($channel);

    $deliveries = $this->deliveriesOf($endpoint);

    expect($deliveries)->toHaveCount(1)
        ->and(sentBody($deliveries[0])['data']['initiated_by'])->toBe('member')
        ->and(sentBody($deliveries[0])['data']['channel'])->toMatchArray(['id' => $channel->id, 'status' => 'disconnected']);
});

it('sends the events of a post made with a test API key to test endpoints only', function () {
    $live = $this->endpoint($this->team);
    $test = $this->endpoint($this->team, ['*'], ['livemode' => false]);
    $channel = $this->fakeChannel($this->team);
    $post = $this->draft($this->user, $this->team, [$channel]);
    $post->forceFill(['livemode' => false])->save();
    $target = $post->targets()->firstOrFail();

    expect(app(WebhookEvents::class)->postEvent(WebhookEventType::PostPublished, $post->id, $this->team->id))->toStartWith('evt_')
        ->and(app(WebhookEvents::class)->postTargetEvent(WebhookEventType::PostTargetPublished, $target->id, $this->team->id))->toStartWith('evt_')
        ->and($this->deliveriesOf($live))->toBeEmpty()
        ->and($this->deliveriesOf($test))->toHaveCount(2)
        ->and(sentBody($this->deliveriesOf($test)[0]))->toMatchArray(['type' => 'post.published', 'livemode' => false, 'test' => false]);

    $post->forceFill(['livemode' => true])->save();

    // A real post is for the live endpoint, and a test endpoint never hears of it.
    expect(app(WebhookEvents::class)->postEvent(WebhookEventType::PostPublished, $post->id, $this->team->id))->not->toBeNull()
        ->and($this->deliveriesOf($live))->toHaveCount(1)
        ->and(sentBody($this->deliveriesOf($live)[0])['livemode'])->toBeTrue()
        ->and($this->deliveriesOf($test))->toHaveCount(2);
});

it('keeps everything that is not made with a test key away from test endpoints', function () {
    $test = $this->endpoint($this->team, ['*'], ['livemode' => false]);

    expect($this->emit($this->team, WebhookEventType::ChannelConnected))->toBeNull()
        ->and($this->deliveriesOf($test))->toBeEmpty()
        ->and(app(WebhookEvents::class)->emit($this->team->id, WebhookEventType::MediaReady, ['media' => ['id' => 'm1']], livemode: false))->toStartWith('evt_')
        ->and($this->deliveriesOf($test))->toHaveCount(1);
});
