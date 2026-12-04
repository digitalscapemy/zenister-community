<?php

use App\Actions\Inbox\IngestInboxItems;
use App\Actions\Inbox\SyncInbox;
use App\Connectors\Inbox\InboxAuthor;
use App\Connectors\Inbox\InboxItem;
use App\Connectors\Inbox\InboxKind;
use App\Enums\ChannelStatus;
use App\Events\Inbox\MessageReceived;
use App\Inbox\InboxSources;
use App\Inbox\ThreadStatus;
use App\Jobs\Inbox\SyncInboxJob;
use App\Models\InboxMessage;
use App\Models\InboxSyncState;
use App\Models\InboxThread;
use App\Models\Post;
use App\Models\PostTarget;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Tests\Feature\Channels\ConnectsChannels;
use Tests\Feature\Inbox\Support\UsesInbox;
use Tests\Feature\Posts\Support\RealChannels;

uses(ConnectsChannels::class, RealChannels::class, UsesInbox::class);

/*
| Storing what a platform reported (once, however often it is reported),
| and the polling that feeds it.
*/

beforeEach(function () {
    $this->freezeSecond();
    [$this->user, $this->team] = $this->workspace();
    $this->withInbox($this->team);
    Http::preventStrayRequests();

    $this->comment = fn (string $id, array $with = []) => new InboxItem(...[
        'kind' => InboxKind::Comment,
        'externalId' => $id,
        'sentAt' => CarbonImmutable::now()->subMinutes(10),
        'body' => 'What time do you open?',
        'author' => new InboxAuthor('555', 'Siti Nur'),
        'threadExternalId' => $id,
        ...$with,
    ]);

    $this->feed = fn (array $comments) => Http::response(['data' => [[
        'id' => '111_900', 'message' => 'Fresh sourdough today', 'permalink_url' => 'https://www.facebook.com/111/posts/900',
        'comments' => ['data' => $comments],
    ]]]);
});

it('stores a message once, however often it is reported', function () {
    Event::fake([MessageReceived::class]);
    $page = $this->facebookPage($this->team);
    $ingest = app(IngestInboxItems::class);

    expect($ingest->handle($page, [($this->comment)('900_1')]))->toBe(1)
        ->and($ingest->handle($page, [($this->comment)('900_1')]))->toBe(0)
        ->and($ingest->handle($page, [($this->comment)('900_1'), ($this->comment)('900_1')]))->toBe(0);

    $thread = InboxThread::query()->sole();

    expect(InboxMessage::query()->count())->toBe(1)
        ->and($thread->kind)->toBe(InboxKind::Comment)
        ->and($thread->team_id)->toBe($this->team->id)
        ->and($thread->participant['name'])->toBe('Siti Nur')
        ->and($thread->unread_count)->toBe(1)
        ->and($thread->message_count)->toBe(1)
        ->and($thread->last_message_preview)->toBe('What time do you open?')
        ->and($thread->status)->toBe(ThreadStatus::Open);

    Event::assertDispatchedTimes(MessageReceived::class, 1);
    Event::assertDispatched(fn (MessageReceived $event) => $event->teamId === $this->team->id
        && $event->threadId === $thread->id && $event->kind === 'comment' && $event->newThread
        && $event->messageId === InboxMessage::query()->sole()->id);
});

it('groups replies under their comment and treats the channel\'s own answer as read', function () {
    Event::fake([MessageReceived::class]);
    $page = $this->facebookPage($this->team);

    // Out of order on purpose: the answer is listed before the comment.
    app(IngestInboxItems::class)->handle($page, [
        ($this->comment)('900_2', ['body' => 'We open at 7.', 'author' => new InboxAuthor('111', 'Corner Bakery'), 'fromSelf' => true, 'threadExternalId' => '900_1', 'parentExternalId' => '900_1', 'sentAt' => CarbonImmutable::now()->subMinutes(5)]),
        ($this->comment)('900_1'),
        // The Page's own top level comment: nobody to talk to.
        ($this->comment)('900_7', ['fromSelf' => true, 'body' => 'First!']),
    ]);

    $thread = InboxThread::query()->sole();

    expect($thread->message_count)->toBe(2)
        ->and($thread->unread_count)->toBe(0)
        ->and($thread->last_message_preview)->toBe('We open at 7.')
        ->and($thread->messages()->orderBy('sent_at')->pluck('direction')->all())->toBe(['in', 'out']);

    Event::assertDispatchedTimes(MessageReceived::class, 1);
});

it('opens a done conversation again when the person writes back, and closes the reply window after a day', function () {
    $page = $this->facebookPage($this->team);
    $ingest = app(IngestInboxItems::class);
    $dm = fn (string $id, int $minutesAgo) => new InboxItem(InboxKind::DirectMessage, $id, CarbonImmutable::now()->subMinutes($minutesAgo), 'Hello', new InboxAuthor('7001', 'Ravi'), threadExternalId: '7001', participant: new InboxAuthor('7001', 'Ravi'));

    $ingest->handle($page, [$dm('m_1', 60 * 30)]);

    $thread = InboxThread::query()->sole();
    $thread->forceFill(['status' => ThreadStatus::Done, 'unread_count' => 0])->save();

    // Meta: 24 hours after the person's last message.
    expect($thread->replyWindowOpen())->toBeFalse();

    $ingest->handle($page, [$dm('m_2', 5)]);

    expect($thread->refresh()->status)->toBe(ThreadStatus::Open)
        ->and($thread->unread_count)->toBe(1)
        ->and($thread->replyWindowOpen())->toBeTrue()
        ->and($thread->reply_window_ends_at->equalTo(now()->subMinutes(5)->addDay()))->toBeTrue();
});

it('joins a reply to the conversation its parent is in, links our own post and learns a missing name', function () {
    $channel = $this->blueskyChannel($this->team);
    $ingest = app(IngestInboxItems::class);
    $ours = "at://{$channel->external_id}/app.bsky.feed.post/3kours";

    $post = Post::factory()->create(['team_id' => $this->team->id]);
    $target = PostTarget::factory()->create(['team_id' => $this->team->id, 'post_id' => $post->id, 'channel_id' => $channel->id, 'platform' => 'bluesky', 'external_id' => $ours]);

    $reply = fn (string $id, ?string $parent, ?InboxAuthor $author) => new InboxItem(InboxKind::Comment, $id, CarbonImmutable::now()->subMinutes(3), 'Nice one', $author, parentExternalId: $parent, postExternalId: $ours);

    $ingest->handle($channel, [$reply('at://bob/1', $ours, new InboxAuthor('did:plc:bob'))]);
    $ingest->handle($channel, [$reply('at://bob/2', 'at://bob/1', new InboxAuthor('did:plc:bob', 'Bob', '@bob.bsky.social'))]);

    $thread = InboxThread::query()->sole();

    expect($thread->external_thread_id)->toBe('at://bob/1')
        ->and($thread->message_count)->toBe(2)
        ->and($thread->post_target_id)->toBe($target->id)
        ->and($thread->participant['name'])->toBe('Bob')
        ->and($thread->participant_search)->toBe('bob @bob.bsky.social');
});

it('marks a message removed, and keeps edits and hidden state of one already stored', function () {
    $location = $this->googleLocation($this->team);
    $ingest = app(IngestInboxItems::class);
    $review = fn (string $body, int $rating) => new InboxItem(InboxKind::Review, 'rev-1', CarbonImmutable::now()->subDay(), $body, new InboxAuthor(name: 'Mei Ling'), threadExternalId: 'rev-1', rating: $rating);

    $ingest->handle($location, [$review('Lovely bread.', 4)]);
    $ingest->handle($location, [$review('Lovely bread, slow service.', 3)]);

    $thread = InboxThread::query()->sole();

    expect($thread->rating)->toBe(3)
        ->and($thread->last_message_preview)->toBe('Lovely bread, slow service.')
        ->and(InboxMessage::query()->sole()->body)->toBe('Lovely bread, slow service.');

    $ingest->handle($location, [InboxItem::removed(InboxKind::Review, 'rev-1')]);

    expect(InboxMessage::query()->sole()->removed_at)->not->toBeNull();
});

it('leaves out what was said before the channel was connected', function () {
    $page = $this->facebookPage($this->team);

    Http::fake(['graph.facebook.com/v27.0/111/feed*' => ($this->feed)([
        ['id' => '900_1', 'message' => 'An old question', 'created_time' => now()->subHour()->toIso8601String(), 'from' => ['id' => '555', 'name' => 'Siti Nur']],
        ['id' => '900_2', 'message' => 'Written while connecting', 'created_time' => now()->subMinutes(2)->toIso8601String(), 'from' => ['id' => '556', 'name' => 'Aina']],
    ])]);

    expect(app(SyncInbox::class)->handle($page, InboxKind::Comment))->toBe(SyncInbox::SYNCED)
        ->and(InboxMessage::query()->pluck('body')->all())->toBe(['Written while connecting']);
});

it('pulls a channel, remembers when, and plans the next pull', function () {
    $page = $this->facebookPage($this->team);
    // Connected yesterday: the comment of an hour ago belongs in its inbox.
    $page->forceFill(['created_at' => now()->subDay()])->save();

    Http::fake(['graph.facebook.com/v27.0/111/feed*' => ($this->feed)([
        ['id' => '900_1', 'message' => 'What time do you open?', 'created_time' => now()->subHour()->toIso8601String(), 'from' => ['id' => '555', 'name' => 'Siti Nur']],
    ])]);

    expect(app(SyncInbox::class)->handle($page, InboxKind::Comment))->toBe(SyncInbox::SYNCED)
        // The same answer again changes nothing.
        ->and(app(SyncInbox::class)->handle($page, InboxKind::Comment))->toBe(SyncInbox::SYNCED);

    $state = InboxSyncState::query()->where('stream', 'comment')->sole();

    expect(InboxThread::query()->count())->toBe(1)
        ->and(InboxMessage::query()->count())->toBe(1)
        ->and($state->last_synced_at->equalTo(now()))->toBeTrue()
        ->and($state->next_sync_at->equalTo(now()->addSeconds(300)))->toBeTrue()
        ->and($state->failures)->toBe(0)
        // No verify token saved: the Page is not subscribed to a webhook nobody set up.
        ->and($this->requestsTo('subscribed_apps'))->toBe([]);
});

it('subscribes the channel to the webhook once when one is set up', function () {
    $page = $this->facebookPage($this->team, credentials: ['webhook_verify_token' => 'verify-me-0123']);

    Http::fake([
        'graph.facebook.com/v27.0/111/subscribed_apps' => Http::response(['success' => true]),
        'graph.facebook.com/v27.0/111/feed*' => ($this->feed)([]),
    ]);

    app(SyncInbox::class)->handle($page, InboxKind::Comment);
    app(SyncInbox::class)->handle($page, InboxKind::Comment);

    expect($this->requestsTo('subscribed_apps', 'POST'))->toHaveCount(1)
        ->and($this->requestsTo('subscribed_apps', 'POST')[0]->data()['subscribed_fields'])->toBe('feed,messages')
        ->and(InboxSyncState::query()->where('stream', InboxSyncState::WEBHOOK)->sole()->last_synced_at)->not->toBeNull();
});

it('writes a failed pull on the sync state and never on the channel', function () {
    $page = $this->facebookPage($this->team);

    Http::fake(['graph.facebook.com/*' => Http::response(['error' => ['code' => 10, 'message' => 'Requires pages_read_user_content']], 403)]);

    expect(app(SyncInbox::class)->handle($page, InboxKind::Comment))->toBe(SyncInbox::FAILED);

    $state = InboxSyncState::query()->where('stream', 'comment')->sole();

    expect($state->failures)->toBe(1)
        ->and($state->last_error_kind)->toBe('auth')
        ->and($state->last_error)->toContain('permission')
        ->and($state->next_sync_at->equalTo(now()->addSeconds(600)))->toBeTrue()
        // A missing inbox permission must not stop the channel from publishing.
        ->and($page->refresh()->status)->toBe(ChannelStatus::Active);
});

it('reads the comments of a Page without Messenger, and does not ask it to reconnect', function () {
    $page = $this->facebookPage($this->team, ['scopes' => array_values(array_diff(self::FB_SCOPES, ['pages_messaging']))]);
    $sources = app(InboxSources::class);

    expect($sources->kindsFor($page))->toBe([InboxKind::Comment])
        ->and($sources->missingScopes($page, InboxKind::DirectMessage))->toBe(['pages_messaging'])
        // A Pages-only Meta app cannot grant pages_messaging: a reconnect would change nothing.
        ->and($sources->needsReconnect($page))->toBeFalse();
});

it('skips what cannot or may not be pulled', function () {
    $page = $this->facebookPage($this->team, ['scopes' => ['pages_show_list', 'pages_manage_posts']]);
    $sources = app(InboxSources::class);

    // Connected without the inbox permissions: "reconnect to enable inbox", not a failure.
    expect($sources->kindsFor($page))->toBe([])
        ->and($sources->needsReconnect($page))->toBeTrue()
        ->and($sources->missingScopes($page, InboxKind::DirectMessage))->toBe(['pages_messaging'])
        ->and(app(SyncInbox::class)->handle($page, InboxKind::Comment))->toBe(SyncInbox::SKIPPED);

    $page->forceFill(['scopes' => self::FB_SCOPES])->save();
    expect($sources->kindsFor($page))->toBe([InboxKind::Comment, InboxKind::DirectMessage]);

    // The plan has no inbox.
    $this->withInbox($this->team, false);
    expect(app(SyncInbox::class)->handle($page, InboxKind::Comment))->toBe(SyncInbox::SKIPPED);

    // A superadmin switched the inbox off for the platform.
    $this->withInbox($this->team);
    $this->enableConnector('facebook', ['app_id' => 'fb-id', 'app_secret' => 'fb-secret-0123456789'], ['inbox_enabled' => false]);

    expect(app(InboxSources::class)->source('facebook'))->toBeNull()
        ->and(app(SyncInbox::class)->handle($page, InboxKind::Comment))->toBe(SyncInbox::SKIPPED)
        ->and(InboxSyncState::query()->count())->toBe(0);
});

it('queues the pulls that are due, each once', function () {
    Queue::fake();

    $page = $this->facebookPage($this->team);
    $location = $this->googleLocation($this->team);
    // No inbox on this plan, and a webhook-only platform: never queued.
    [, $other] = $this->workspace();
    $this->withInbox($other, false);
    $this->facebookPage($other, ['external_id' => '999']);
    $this->telegramChannel($this->team);

    $this->artisan('inbox:sync')->expectsOutputToContain('Queued 3 inbox pull(s).')->assertSuccessful();

    Queue::assertPushed(SyncInboxJob::class, 3);
    Queue::assertPushed(fn (SyncInboxJob $job) => $job->channelId === $page->id && $job->kind === 'comment');
    Queue::assertPushed(fn (SyncInboxJob $job) => $job->channelId === $page->id && $job->kind === 'dm');
    Queue::assertPushed(fn (SyncInboxJob $job) => $job->channelId === $location->id && $job->kind === 'review');

    // A minute later nothing is due yet; with --force everything is.
    $this->artisan('inbox:sync')->expectsOutputToContain('Queued 0 inbox pull(s).')->assertSuccessful();
    $this->artisan('inbox:sync', ['--force' => true, '--channel' => $location->id])->expectsOutputToContain('Queued 1 inbox pull(s).')->assertSuccessful();
});

it('gives up on a reply that never left "sending"', function () {
    $page = $this->facebookPage($this->team);
    $thread = InboxThread::factory()->on($page)->create();
    $lost = InboxMessage::factory()->in($thread)->outbound(InboxMessage::PENDING)->create(['external_id' => null, 'created_at' => now()->subMinutes(30)]);
    $fresh = InboxMessage::factory()->in($thread)->outbound(InboxMessage::PENDING)->create(['external_id' => null]);

    Queue::fake();
    $this->artisan('inbox:sync')->assertSuccessful();

    expect($lost->refresh()->delivery_status)->toBe(InboxMessage::FAILED)
        ->and($lost->error_code)->toBe('outcome_unknown')
        ->and($fresh->refresh()->delivery_status)->toBe(InboxMessage::PENDING);
});
