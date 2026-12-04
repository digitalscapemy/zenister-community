<?php

use App\Actions\Inbox\DeliverReply;
use App\Actions\Inbox\IngestInboxItems;
use App\Actions\Inbox\UpdateThread;
use App\Actions\Webhooks\RedeliverWebhook;
use App\Actions\Webhooks\SendTestWebhook;
use App\Actions\Webhooks\UpdateWebhookEndpoint;
use App\Connectors\Inbox\InboxAuthor;
use App\Connectors\Inbox\InboxItem;
use App\Connectors\Inbox\InboxKind;
use App\Entitlements\Entitlements;
use App\Entitlements\Feature;
use App\Entitlements\Limit;
use App\Entitlements\TeamEntitlements;
use App\Enums\BatchStatus;
use App\Enums\MediaStatus;
use App\Enums\WebhookDeliveryStatus;
use App\Enums\WebhookEndpointStatus;
use App\Events\Inbox\MessageReceived;
use App\Exceptions\FeatureNotInPlan;
use App\Exceptions\PlanLimitReached;
use App\Inbox\ThreadStatus;
use App\Jobs\DeliverWebhookJob;
use App\Models\BatchImport;
use App\Models\Channel;
use App\Models\InboxMessage;
use App\Models\InboxThread;
use App\Models\Media;
use App\Models\WebhookDelivery;
use App\Models\WebhookEndpoint;
use App\Support\SafeHttp;
use App\Webhooks\WebhookEvents;
use App\Webhooks\WebhookEventType;
use App\Webhooks\WebhookSender;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Feature\Inbox\Support\UsesInbox;
use Tests\Feature\Posts\Support\RealChannels;
use Tests\Feature\Webhooks\Outbound\SendsWebhooks;

uses(SendsWebhooks::class, RealChannels::class, UsesInbox::class);

/*
| The events that used to be silent: inbox, media and plan limits. Then the
| channel filter and the live/test mode of an endpoint as the settings page
| saves them, and the plan gate on everything that sends.
*/

beforeEach(function () {
    $this->freezeSecond();
    [$this->user, $this->team] = $this->workspace();
    $this->setUpWebhooks($this->team);
    $this->planFor($this->team, [Feature::Api->value => true, Feature::Inbox->value => true, TeamEntitlements::CONNECTORS => '*']);
    app()->forgetScopedInstances();
    Queue::fake([DeliverWebhookJob::class]);
    $this->actingAs($this->user);
    $this->withoutVite();

    $this->base = "/settings/workspaces/{$this->team->slug}/webhooks";
    $this->page = $this->facebookPage($this->team);
    $this->body = fn (WebhookDelivery $delivery): array => json_decode($delivery->payload, true, 512, JSON_THROW_ON_ERROR);
    $this->types = fn (WebhookEndpoint $endpoint): array => array_map(fn (WebhookDelivery $delivery) => $delivery->event_type, $this->deliveriesOf($endpoint));
    $this->comment = fn (string $id, array $with = []) => new InboxItem(...[
        'kind' => InboxKind::Comment, 'externalId' => $id, 'sentAt' => CarbonImmutable::now(), 'body' => 'What time do you open?',
        'author' => new InboxAuthor('555', 'Siti Nur', '@sitinur'), ...$with,
    ]);
});

afterEach(fn () => SafeHttp::resolveUsing(null));

/*
| Inbox
*/
it('announces a new conversation and its first message, then only the messages after it', function () {
    $hook = $this->endpoint($this->team);

    app(IngestInboxItems::class)->handle($this->page, [($this->comment)('900_1', ['attachments' => [['type' => 'photo', 'url' => 'https://cdn.example/a.jpg']]])]);

    $thread = InboxThread::query()->sole();
    $message = InboxMessage::query()->sole();
    $deliveries = $this->deliveriesOf($hook);

    expect(($this->types)($hook))->toBe(['thread.created', 'message.received'])
        ->and(($this->body)($deliveries[0])['data']['thread'])->toMatchArray([
            'id' => $thread->id, 'channel_id' => $this->page->id, 'platform' => 'facebook', 'kind' => 'comment', 'status' => 'open',
            'assignee_member_id' => null, 'participant' => ['name' => 'Siti Nur', 'handle' => '@sitinur'], 'last_message_preview' => 'What time do you open?',
        ])
        ->and(($this->body)($deliveries[1]))->toMatchArray(['type' => 'message.received', 'livemode' => true, 'workspace_id' => $this->team->id])
        ->and(($this->body)($deliveries[1])['data']['message'])->toMatchArray([
            'id' => $message->id, 'thread_id' => $thread->id, 'kind' => 'inbound', 'text' => 'What time do you open?',
            'author' => ['type' => 'participant', 'name' => 'Siti Nur'], 'status' => 'received', 'error' => null,
            'attachments' => [['type' => 'image', 'url' => 'https://cdn.example/a.jpg', 'name' => 'a.jpg', 'preview_url' => null]],
        ])
        ->and(($this->body)($deliveries[1])['data']['thread']['id'])->toBe($thread->id);

    Queue::assertPushed(DeliverWebhookJob::class, 2);

    // The same message again says nothing; a reply in the conversation is a message only; the channel's own answer is neither.
    app(IngestInboxItems::class)->handle($this->page, [
        ($this->comment)('900_1'),
        ($this->comment)('900_2', ['threadExternalId' => '900_1', 'parentExternalId' => '900_1', 'body' => 'Hello?']),
        ($this->comment)('900_3', ['threadExternalId' => '900_1', 'fromSelf' => true, 'author' => new InboxAuthor('111', 'Corner Bakery'), 'body' => 'We open at 7.']),
    ]);

    expect(($this->types)($hook))->toBe(['thread.created', 'message.received', 'message.received']);
});

it('sends inbox events only to endpoints that asked for them and for that channel', function () {
    $messages = $this->endpoint($this->team, ['message.received']);
    $otherChannel = $this->endpoint($this->team, ['*'], ['channel_ids' => [$this->blueskyChannel($this->team)->id]]);
    $thisChannel = $this->endpoint($this->team, ['*'], ['channel_ids' => [$this->page->id]]);
    $test = $this->endpoint($this->team, ['*'], ['livemode' => false]);

    app(IngestInboxItems::class)->handle($this->page, [($this->comment)('900_1')]);

    expect(($this->types)($messages))->toBe(['message.received'])
        ->and(($this->types)($otherChannel))->toBe([])
        ->and(($this->types)($thisChannel))->toBe(['thread.created', 'message.received'])
        ->and(($this->types)($test))->toBe([]);
});

it('ignores an event that is fired under the name of the inbox event but is not one', function () {
    $hook = $this->endpoint($this->team);

    // Flows listens to this event by name, and its tests fire plain objects.
    event(MessageReceived::class, [(object) ['teamId' => $this->team->id, 'messageId' => 'x']]);

    expect($this->deliveriesOf($hook))->toBeEmpty();
});

it('announces a status, owner or snooze change with what changed', function () {
    $hook = $this->endpoint($this->team, ['thread.updated']);
    $thread = InboxThread::factory()->on($this->page)->create();
    $update = app(UpdateThread::class);
    $until = CarbonImmutable::now()->addDay();

    $update->handle($thread, $this->user, ThreadStatus::Done, $this->user->id);
    // Nothing changes: nothing is said.
    $update->handle($thread, $this->user, ThreadStatus::Done, $this->user->id);
    $update->handle($thread, $this->user, ThreadStatus::Open);
    $update->handle($thread, $this->user, null, UpdateThread::KEEP, $until);

    $deliveries = $this->deliveriesOf($hook);

    expect($deliveries)->toHaveCount(3)
        ->and(($this->body)($deliveries[0])['data'])->toMatchArray(['changes' => [
            'status' => ['from' => 'open', 'to' => 'done'],
            'assignee_member_id' => ['from' => null, 'to' => $this->user->id],
        ]])
        ->and(($this->body)($deliveries[0])['data']['thread'])->toMatchArray(['id' => $thread->id, 'status' => 'done', 'assignee_member_id' => $this->user->id])
        ->and(($this->body)($deliveries[1])['data']['changes'])->toBe(['status' => ['from' => 'done', 'to' => 'open']])
        ->and(($this->body)($deliveries[2])['data']['changes'])->toBe(['snoozed_until' => ['from' => null, 'to' => $until->utc()->format('Y-m-d\TH:i:s\Z')]])
        ->and(($this->body)($deliveries[2])['data']['thread']['snoozed_until'])->toBe($until->utc()->format('Y-m-d\TH:i:s\Z'));
});

it('announces a reply its platform refused', function () {
    $hook = $this->endpoint($this->team, ['message.failed']);
    $thread = InboxThread::factory()->on($this->page)->create();
    $reply = InboxMessage::factory()->in($thread)->outbound(InboxMessage::PENDING)->create(['external_id' => null, 'body' => 'We open at 7.', 'sent_by' => $this->user->id, 'sent_via' => 'web']);

    Http::fake(['graph.facebook.com/*' => Http::response(['error' => ['message' => 'Unsupported post request.', 'code' => 100, 'type' => 'GraphMethodException']], 400)]);

    app(DeliverReply::class)->handle($reply->id);

    $delivery = $this->deliveriesOf($hook)[0];

    expect($reply->fresh()->delivery_status)->toBe(InboxMessage::FAILED)
        ->and(($this->body)($delivery)['type'])->toBe('message.failed')
        ->and(($this->body)($delivery)['data']['message'])->toMatchArray([
            'id' => $reply->id, 'kind' => 'outbound', 'status' => 'failed', 'text' => 'We open at 7.',
            'author' => ['type' => 'member', 'name' => $this->user->name],
        ])
        ->and(($this->body)($delivery)['data']['message']['error']['message'])->not->toBeEmpty()
        ->and(($this->body)($delivery)['data']['thread']['id'])->toBe($thread->id);
});

/*
| Media
*/
it('announces media that is ready or failed, test media to test endpoints', function () {
    $live = $this->endpoint($this->team, ['media.ready', 'media.failed']);
    $test = $this->endpoint($this->team, ['*'], ['livemode' => false]);
    $events = app(WebhookEvents::class);

    $ready = Media::factory()->create(['team_id' => $this->team->id, 'original_name' => 'bread.jpg']);
    $failed = Media::factory()->failed('corrupt_file')->create(['team_id' => $this->team->id]);
    $processing = Media::factory()->create(['team_id' => $this->team->id, 'status' => MediaStatus::Processing]);
    $fromTestKey = Media::factory()->create(['team_id' => $this->team->id, 'livemode' => false]);

    expect($ready->status)->toBe(MediaStatus::Ready)
        ->and($events->mediaProcessed($ready))->toStartWith('evt_')
        ->and($events->mediaProcessed($failed))->toStartWith('evt_')
        ->and($events->mediaProcessed($processing))->toBeNull()
        ->and($events->mediaProcessed($fromTestKey))->toStartWith('evt_');

    $deliveries = $this->deliveriesOf($live);

    expect(($this->types)($live))->toBe(['media.ready', 'media.failed'])
        ->and(($this->body)($deliveries[0])['data']['media'])->toMatchArray(['id' => $ready->id, 'status' => 'ready', 'filename' => 'bread.jpg', 'error' => null])
        ->and(($this->body)($deliveries[1])['data']['media']['error']['code'])->toBe('corrupt_file')
        ->and(($this->types)($test))->toBe(['media.ready'])
        ->and(($this->body)($this->deliveriesOf($test)[0]))->toMatchArray(['livemode' => false]);
});

it('fires the media events from the place media is processed', function () {
    $source = file_get_contents(app_path('Actions/Media/ProcessMedia.php'));

    expect(substr_count($source, 'app(WebhookEvents::class)->mediaProcessed($media)'))->toBe(2);
});

/*
| Plan limits
*/
it('announces a plan limit that turned something away, once a day, even though the refusal rolls back', function () {
    Cache::flush();
    $hook = $this->endpoint($this->team, ['usage.limit_reached']);
    $this->planFor($this->team, [Feature::Api->value => true, Limit::Channels->value => 1]);
    app()->forgetScopedInstances();

    $attempt = fn () => DB::transaction(fn () => app(Entitlements::class)->for($this->team)->ensure(Limit::Channels));

    expect($attempt)->toThrow(PlanLimitReached::class)
        ->and($attempt)->toThrow(PlanLimitReached::class);

    $deliveries = $this->deliveriesOf($hook);

    expect($deliveries)->toHaveCount(1)
        ->and(($this->body)($deliveries[0])['data'])->toMatchArray(['limit' => 'channels', 'used' => 1, 'allowed' => 1])
        ->and(($this->body)($deliveries[0])['data']['upgrade_url'])->toContain("/settings/workspaces/{$this->team->slug}/billing");

    // The next day it is said again.
    $this->travel(1)->days();
    Cache::flush();

    expect($attempt)->toThrow(PlanLimitReached::class)
        ->and($this->deliveriesOf($hook))->toHaveCount(2);
});

it('announces a metered limit when a reservation is refused', function () {
    Cache::flush();
    $hook = $this->endpoint($this->team, ['usage.limit_reached']);
    $this->planFor($this->team, [Feature::Api->value => true, Limit::PostsMonthly->value => 1]);
    app()->forgetScopedInstances();

    $plan = app(Entitlements::class)->for($this->team);
    $plan->reserve(Limit::PostsMonthly);

    expect($this->deliveriesOf($hook))->toBeEmpty()
        ->and(fn () => $plan->reserve(Limit::PostsMonthly))->toThrow(PlanLimitReached::class)
        ->and(($this->body)($this->deliveriesOf($hook)[0])['data'])->toMatchArray(['limit' => 'posts_per_month', 'used' => 1, 'allowed' => 1]);
});

/*
| The endpoint form: channels and mode
*/
it('gives the form the channels to pick from', function () {
    $this->get($this->base)->assertOk()->assertInertia(fn (Assert $page) => $page
        ->has('channels', 1)
        ->where('channels.0', ['id' => $this->page->id, 'platform' => 'facebook', 'name' => 'Corner Bakery', 'handle' => $this->page->handle])
        ->where('upgradeUrl', fn (string $url) => str_contains($url, "/settings/workspaces/{$this->team->slug}/billing")));
});

it('limits an endpoint to some channels, and lifts the limit again', function () {
    $bluesky = $this->blueskyChannel($this->team);

    $this->post($this->base, ['url' => 'https://hooks.example.org/in', 'events' => ['*'], 'channel_ids' => [$this->page->id]])->assertRedirect($this->base);

    $hook = WebhookEndpoint::query()->sole();

    expect($hook->channel_ids)->toBe([$this->page->id])
        ->and($hook->livemode)->toBeTrue();

    $this->get($this->base)->assertInertia(fn (Assert $page) => $page->where('endpoints.0.channel_ids', [$this->page->id])->where('endpoints.0.livemode', true));

    // Events about another channel pass it by; ones about no channel at all still arrive.
    expect($this->emit($this->team, WebhookEventType::PostPublished, [$bluesky->id]))->toBeNull()
        ->and($this->emit($this->team, WebhookEventType::PostPublished, [$this->page->id]))->not->toBeNull()
        ->and($this->emit($this->team, WebhookEventType::MediaReady))->not->toBeNull();

    $this->patch("{$this->base}/{$hook->id}", ['channel_ids' => [$this->page->id, $bluesky->id]])->assertRedirect($this->base);

    expect($hook->fresh()->channel_ids)->toEqualCanonicalizing([$this->page->id, $bluesky->id]);

    $this->patch("{$this->base}/{$hook->id}", ['channel_ids' => []])->assertRedirect($this->base);

    expect($hook->fresh()->channel_ids)->toBeNull();
});

it('refuses a channel of another workspace in the filter', function () {
    [, $otherTeam] = $this->workspace();
    $foreign = $this->fakeChannel($otherTeam);

    $this->post($this->base, ['url' => 'https://hooks.example.org/in', 'events' => ['*'], 'channel_ids' => [$foreign->id]])->assertSessionHasErrors('channel_ids');

    expect(WebhookEndpoint::query()->count())->toBe(0);
});

it('makes a test endpoint, whose mode cannot be changed afterwards', function () {
    Http::fake(['hooks.example.org/*' => Http::response('ok')]);

    $this->post($this->base, ['url' => 'https://hooks.example.org/test', 'events' => ['*'], 'livemode' => false])->assertRedirect($this->base);

    $hook = WebhookEndpoint::query()->sole();

    expect($hook->livemode)->toBeFalse();

    $this->patch("{$this->base}/{$hook->id}", ['livemode' => true, 'description' => 'Staging'])->assertRedirect($this->base);

    expect($hook->fresh()->livemode)->toBeFalse()
        ->and($hook->fresh()->description)->toBe('Staging');

    // Its own test event says which mode it is in.
    $this->post("{$this->base}/{$hook->id}/test")->assertRedirect($this->base);

    expect(($this->body)(WebhookDelivery::query()->sole()))->toMatchArray(['type' => 'webhook.test', 'test' => true, 'livemode' => false]);

    $this->post($this->base, ['url' => 'https://hooks.example.org/odd', 'events' => ['*'], 'livemode' => 'sometimes'])->assertSessionHasErrors('livemode');
});

/*
| The plan decides whether anything is sent
*/
it('sends no test, no resend and saves no change once the plan has no API access', function () {
    $hook = $this->endpoint($this->team, ['*'], ['url' => 'https://hooks.example.org/in']);
    $delivery = $this->delivery($hook);
    $this->withApiAccess($this->team, false);

    expect(fn () => app(SendTestWebhook::class)->handle($this->user, $hook))->toThrow(FeatureNotInPlan::class)
        ->and(fn () => app(RedeliverWebhook::class)->handle($this->user, $delivery))->toThrow(FeatureNotInPlan::class)
        ->and(fn () => app(UpdateWebhookEndpoint::class)->handle($this->user, $hook, ['url' => 'https://hooks.example.org/other']))->toThrow(FeatureNotInPlan::class)
        ->and(fn () => app(UpdateWebhookEndpoint::class)->handle($this->user, $hook, ['events' => ['post.failed']]))->toThrow(FeatureNotInPlan::class)
        ->and(fn () => app(UpdateWebhookEndpoint::class)->handle($this->user, $hook, ['status' => 'paused', 'description' => 'x']))->toThrow(FeatureNotInPlan::class);

    $this->post("{$this->base}/{$hook->id}/test")->assertStatus(302);

    expect(WebhookDelivery::query()->count())->toBe(1)
        ->and($hook->fresh()->url)->toBe('https://hooks.example.org/in')
        ->and($hook->fresh()->events)->toBe(['*']);

    // Pausing is still possible, and the endpoint is kept.
    expect(app(UpdateWebhookEndpoint::class)->handle($this->user, $hook, ['status' => 'paused'])->status)->toBe(WebhookEndpointStatus::Paused);

    $this->get($this->base)->assertOk()->assertInertia(fn (Assert $page) => $page->where('available', false)->has('endpoints', 1));
});

it('stops delivering and retrying after a downgrade, without blaming the endpoint', function () {
    Http::fake(['hooks.example.org/*' => Http::response('down', 500)]);
    $hook = $this->endpoint($this->team, ['*'], ['url' => 'https://hooks.example.org/in']);
    $sender = app(WebhookSender::class);

    $retrying = $sender->attempt($this->delivery($hook)->id);

    expect($retrying->status)->toBe(WebhookDeliveryStatus::Pending)
        ->and($retrying->next_attempt_at)->not->toBeNull();

    $fresh = $this->delivery($hook);
    $this->withApiAccess($this->team, false);
    $this->travelTo($retrying->next_attempt_at);
    $sender = app(WebhookSender::class);

    $stopped = $sender->attempt($retrying->id);
    $unsent = $sender->attempt($fresh->id);

    expect($stopped->status)->toBe(WebhookDeliveryStatus::Failed)
        ->and($stopped->error)->toBe(WebhookSender::ERROR_NOT_IN_PLAN)
        ->and($stopped->next_attempt_at)->toBeNull()
        ->and($stopped->attempts)->toBe(1)
        ->and($unsent->status)->toBe(WebhookDeliveryStatus::Failed)
        ->and($unsent->error)->toBe('not_in_plan')
        ->and($unsent->attempts)->toBe(0)
        // One request in all: the attempt before the downgrade.
        ->and(Http::recorded())->toHaveCount(1)
        ->and($hook->fresh()->status)->toBe(WebhookEndpointStatus::Enabled)
        ->and($hook->fresh()->consecutive_failures)->toBe(1)
        ->and(WebhookEndpoint::query()->count())->toBe(1);
});

it('announces a finished batch and a channel whose numbers were read', function () {
    $hook = $this->endpoint($this->team, ['batch.completed', 'insights.synced']);
    $events = app(WebhookEvents::class);

    $batch = (new BatchImport)->forceFill([
        'team_id' => $this->team->id,
        'status' => BatchStatus::Completed,
        'total_rows' => 5,
        'scheduled_rows' => 4,
        'failed_rows' => 1,
    ]);
    $batch->id = (string) Str::uuid();

    $channel = Channel::factory()->create(['team_id' => $this->team->id]);

    expect($events->batchCompleted($batch))->toStartWith('evt_')
        ->and($events->insightsSynced($channel, CarbonImmutable::parse('2026-11-25 02:00:00', 'UTC'), 18))->toStartWith('evt_');

    $deliveries = $this->deliveriesOf($hook);

    expect(($this->types)($hook))->toBe(['batch.completed', 'insights.synced'])
        ->and(($this->body)($deliveries[0])['data']['batch'])->toMatchArray(['id' => $batch->id, 'status' => 'completed'])
        ->and(($this->body)($deliveries[0])['data']['batch']['counts'])->toMatchArray(['total' => 5, 'scheduled' => 4, 'failed' => 1])
        ->and(($this->body)($deliveries[1])['data'])->toBe(['channel_id' => $channel->id, 'synced_at' => '2026-11-25T02:00:00Z', 'posts_updated' => 18]);
});
