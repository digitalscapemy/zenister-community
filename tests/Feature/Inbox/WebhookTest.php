<?php

use App\Connectors\ConnectorApps;
use App\Connectors\Inbox\InboxKind;
use App\Jobs\Inbox\IngestInboxWebhookJob;
use App\Jobs\Inbox\SyncInboxJob;
use App\Models\InboxMessage;
use App\Models\InboxThread;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Tests\Feature\Channels\ConnectsChannels;
use Tests\Feature\Inbox\Support\UsesInbox;
use Tests\Feature\Posts\Support\RealChannels;

uses(ConnectsChannels::class, RealChannels::class, UsesInbox::class);

/*
| Inbound platform webhooks: Meta's handshake and signature, what a
| verified event becomes, and the Telegram bot's updates.
*/

const META_SECRET = 'fb-secret-0123456789';

beforeEach(function () {
    $this->freezeSecond();
    [$this->user, $this->team] = $this->workspace();
    $this->withInbox($this->team);
    Http::preventStrayRequests();

    $this->page = $this->facebookPage($this->team, credentials: ['webhook_verify_token' => 'verify-me-0123']);
    $this->url = '/webhooks/platform/facebook/'.app(ConnectorApps::class)->activeApp('facebook')->id;

    $this->signed = function (array $payload, string $secret = META_SECRET, ?string $url = null) {
        $body = json_encode($payload);

        return $this->call('POST', $url ?? $this->url, [], [], [], [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_X_HUB_SIGNATURE_256' => 'sha256='.hash_hmac('sha256', $body, $secret),
        ], $body);
    };

    $this->commentEvent = fn (array $value = []) => ['object' => 'page', 'entry' => [['id' => '111', 'time' => now()->getTimestamp(), 'changes' => [[
        'field' => 'feed',
        'value' => ['item' => 'comment', 'verb' => 'add', 'comment_id' => '900_1', 'post_id' => '111_900', 'parent_id' => '111_900',
            'from' => ['id' => '555', 'name' => 'Siti Nur'], 'message' => 'What time do you open?', 'created_time' => now()->subMinute()->getTimestamp(), ...$value],
    ]]]]];
});

it('answers the subscription handshake only with the right verify token', function () {
    $this->get($this->url.'?hub.mode=subscribe&hub.verify_token=verify-me-0123&hub.challenge=1158201444')
        ->assertOk()
        ->assertContent('1158201444');

    $this->get($this->url.'?hub.mode=subscribe&hub.verify_token=wrong&hub.challenge=1158201444')->assertForbidden();
    $this->get($this->url.'?hub.mode=unsubscribe&hub.verify_token=verify-me-0123&hub.challenge=1')->assertForbidden();
    $this->get('/webhooks/platform/facebook/00000000-0000-0000-0000-000000000000?hub.mode=subscribe&hub.verify_token=verify-me-0123&hub.challenge=1')->assertNotFound();
});

it('refuses every handshake while no verify token is saved', function () {
    $this->instagramAccount($this->team);
    $url = '/webhooks/platform/instagram/'.app(ConnectorApps::class)->activeApp('instagram')->id;

    $this->get($url.'?hub.mode=subscribe&hub.verify_token=&hub.challenge=1')->assertForbidden();
    $this->get($url.'?hub.mode=subscribe&hub.challenge=1')->assertForbidden();
});

it('refuses an event that is not signed with the app secret', function () {
    Queue::fake();

    ($this->signed)(($this->commentEvent)(), 'someone-elses-secret')->assertForbidden();
    $this->postJson($this->url, ($this->commentEvent)())->assertForbidden();

    Queue::assertNothingPushed();
});

it('only verifies and queues: a job reads the payload', function () {
    Queue::fake();

    ($this->signed)(($this->commentEvent)())->assertOk()->assertContent('EVENT_RECEIVED');

    Queue::assertPushed(fn (IngestInboxWebhookJob $job) => $job->platform === 'facebook' && $job->payload['object'] === 'page');
});

it('stores a comment from a webhook, for every workspace that connected the Page, once', function () {
    [, $second] = $this->workspace();
    $this->withInbox($second);
    $this->facebookPage($second);
    // Same Page, but this workspace's plan has no inbox.
    [, $third] = $this->workspace();
    $this->withInbox($third, false);
    $this->facebookPage($third);

    ($this->signed)(($this->commentEvent)())->assertOk();
    // Meta delivers again when it is not sure.
    ($this->signed)(($this->commentEvent)())->assertOk();

    expect(InboxThread::query()->count())->toBe(2)
        ->and(InboxMessage::query()->count())->toBe(2)
        ->and(InboxThread::query()->pluck('team_id')->sort()->values()->all())->toBe(collect([$this->team->id, $second->id])->sort()->values()->all());

    $thread = InboxThread::query()->where('team_id', $this->team->id)->sole();

    expect($thread->kind)->toBe(InboxKind::Comment)
        ->and($thread->external_thread_id)->toBe('900_1')
        ->and($thread->external_post_id)->toBe('111_900')
        ->and($thread->participant['name'])->toBe('Siti Nur')
        ->and($thread->unread_count)->toBe(1);
});

it('puts a reply under its comment, removes what was deleted and asks again for what it cannot read', function () {
    ($this->signed)(($this->commentEvent)())->assertOk();
    ($this->signed)(($this->commentEvent)(['comment_id' => '900_2', 'parent_id' => '900_1', 'message' => 'And on Sunday?']))->assertOk();

    expect(InboxThread::query()->sole()->message_count)->toBe(2);

    ($this->signed)(($this->commentEvent)(['comment_id' => '900_2', 'verb' => 'remove']))->assertOk();

    expect(InboxMessage::query()->where('external_id', '900_2')->sole()->removed_at)->not->toBeNull();

    Queue::fake([SyncInboxJob::class]);
    ($this->signed)(($this->commentEvent)(['verb' => 'hide']))->assertOk();

    Queue::assertPushed(fn (SyncInboxJob $job) => $job->channelId === $this->page->id && $job->kind === 'comment');
});

it('stores Messenger and Instagram direct messages from their webhooks', function () {
    ($this->signed)(['object' => 'page', 'entry' => [['id' => '111', 'messaging' => [
        ['sender' => ['id' => '7001'], 'recipient' => ['id' => '111'], 'timestamp' => now()->getTimestampMs(), 'message' => ['mid' => 'm_1', 'text' => 'Are you open today?']],
        ['sender' => ['id' => '111'], 'recipient' => ['id' => '7001'], 'timestamp' => now()->getTimestampMs(), 'message' => ['mid' => 'm_2', 'text' => 'Yes!', 'is_echo' => true]],
    ]]]])->assertOk();

    $messenger = InboxThread::query()->where('platform', 'facebook')->sole();

    expect($messenger->kind)->toBe(InboxKind::DirectMessage)
        ->and($messenger->external_thread_id)->toBe('7001')
        ->and($messenger->message_count)->toBe(2)
        // Our own echo answered it.
        ->and($messenger->unread_count)->toBe(0)
        ->and($messenger->reply_window_ends_at->equalTo(now()->addDay()))->toBeTrue();

    $this->instagramAccount($this->team, credentials: ['webhook_verify_token' => 'verify-ig']);
    $url = '/webhooks/platform/instagram/'.app(ConnectorApps::class)->activeApp('instagram')->id;

    ($this->signed)(['object' => 'instagram', 'entry' => [['id' => '17841400000000001', 'time' => now()->getTimestamp(),
        'changes' => [['field' => 'comments', 'value' => ['id' => 'c-1', 'text' => 'Looks great', 'from' => ['id' => '9001', 'username' => 'sitinur_'], 'media' => ['id' => 'media-1']]]],
        'messaging' => [['sender' => ['id' => '9002'], 'recipient' => ['id' => '17841400000000001'], 'timestamp' => now()->getTimestampMs(), 'message' => ['mid' => 'ig-m-1', 'text' => 'Do you deliver?']]],
    ]]], 'ig-secret-0123456789', $url)->assertOk();

    expect(InboxThread::query()->where('platform', 'instagram')->orderBy('kind')->pluck('kind')->all())->toBe([InboxKind::Comment, InboxKind::DirectMessage])
        ->and(InboxThread::query()->where('platform', 'instagram')->where('kind', 'comment')->sole()->participant['handle'])->toBe('@sitinur_');
});

it('feeds the inbox from the Telegram bot\'s updates, for a connected group only', function () {
    $this->enableConnector('telegram', ['bot_token' => '123456:AAF-test-token-0123456789abcdefghij', 'bot_username' => 'ZenisterBot', 'webhook_secret' => 'tg-secret-0123']);
    $group = $this->telegramChannel($this->team);
    $this->enableConnector('telegram', ['bot_token' => '123456:AAF-test-token-0123456789abcdefghij', 'bot_username' => 'ZenisterBot', 'webhook_secret' => 'tg-secret-0123']);

    $url = '/webhooks/platform/telegram/'.app(ConnectorApps::class)->activeApp('telegram')->id;

    $update = fn (int $chatId, string $text) => $this->postJson($url, ['update_id' => 1, 'message' => [
        'message_id' => 42, 'date' => now()->getTimestamp(), 'chat' => ['id' => $chatId, 'type' => 'supergroup'],
        'from' => ['id' => 9, 'first_name' => 'Bob'], 'text' => $text,
    ]], ['X-Telegram-Bot-Api-Secret-Token' => 'tg-secret-0123']);

    $update(-1001234567890, 'just chatting')->assertOk();
    // A group nobody connected.
    $update(-100999, '@ZenisterBot hello')->assertOk();

    expect(InboxThread::query()->count())->toBe(0);

    $update(-1001234567890, '@ZenisterBot when is the next update?')->assertOk();

    $thread = InboxThread::query()->sole();

    expect($thread->channel_id)->toBe($group->id)
        ->and($thread->kind)->toBe(InboxKind::Mention)
        ->and($thread->participant['name'])->toBe('Bob');
});
