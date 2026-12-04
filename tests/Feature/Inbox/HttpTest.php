<?php

use App\Actions\Inbox\IngestInboxItems;
use App\Connectors\Inbox\InboxItem;
use App\Connectors\Inbox\InboxKind;
use App\Connectors\Runtime\TokenSet;
use App\Enums\ChannelStatus;
use App\Enums\TeamRole;
use App\Events\Inbox\ReplyFailed;
use App\Inbox\ThreadStatus;
use App\Jobs\Inbox\SyncInboxJob;
use App\Models\InboxMessage;
use App\Models\InboxNote;
use App\Models\InboxThread;
use App\Models\SavedReply;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Feature\Channels\ConnectsChannels;
use Tests\Feature\Inbox\Support\UsesInbox;
use Tests\Feature\Posts\Support\RealChannels;

uses(ConnectsChannels::class, RealChannels::class, UsesInbox::class);

/*
| The Inbox screen and its JSON: what each role may see and do, and that a
| reply, a note and an action end up where they should.
*/

beforeEach(function () {
    $this->freezeSecond();
    [$this->user, $this->team] = $this->workspace();
    $this->withInbox($this->team);
    $this->actingAs($this->user);
    Http::preventStrayRequests();

    $this->page = $this->facebookPage($this->team);
    $this->base = '/app/inbox';

    $this->thread = fn (array $attributes = [], ?string $body = 'What time do you open?') => tap(
        InboxThread::factory()->on($this->page)->create(['last_message_preview' => $body, ...$attributes]),
        fn (InboxThread $thread) => InboxMessage::factory()->in($thread)->create(['external_id' => $thread->external_thread_id, 'body' => $body, 'sent_at' => $thread->last_message_at]),
    );

    $this->member = function (TeamRole $role): User {
        $user = User::factory()->create();
        $this->team->members()->attach($user, ['role' => $role->value]);
        $user->switchTeam($this->team);

        return $user->fresh();
    };
});

it('shows the screen with the channels that have an inbox and who can be assigned', function () {
    $blog = $this->wordpressChannel($this->team);
    $this->enableConnector('tumblr', ['consumer_key' => 'tumblr-key', 'consumer_secret' => 'tumblr-secret-0123456789']);
    $tumblr = $this->channelWithTokens($this->team, 'tumblr', new TokenSet('tumblr-token'), ['external_id' => 'bakery.tumblr.com', 'kind' => 'blog', 'name' => 'Bakery blog']);
    $old = $this->instagramAccount($this->team, ['scopes' => ['instagram_business_basic', 'instagram_business_content_publish']]);

    $response = $this->withoutVite()->get($this->base.'?thread=not-a-uuid')->assertOk()->assertInertia(fn (Assert $page) => $page
        ->component('inbox')
        ->where('locked', false)
        ->has('channels', 4)
        // Facebook, Instagram and WordPress: the platforms that are switched on here and have an inbox.
        ->has('platforms', 3)
        ->where('members.0.id', $this->user->id)
        ->where('me', $this->user->id)
        ->where('initialThread', null));

    $channels = collect($response->viewData('page')['props']['channels'])->keyBy('id');

    expect($channels[$this->page->id]['inbox'])->toBe('ready')
        ->and($channels[$this->page->id]['kinds'])->toBe(['comment', 'dm'])
        // Comments on the site's articles.
        ->and($channels[$blog->id]['inbox'])->toBe('ready')
        ->and($channels[$blog->id]['kinds'])->toBe(['comment'])
        // No inbox on this platform.
        ->and($channels[$tumblr->id]['inbox'])->toBe('none')
        // Connected before the inbox existed: reconnect to enable it, not an error.
        ->and($channels[$old->id]['inbox'])->toBe('reconnect')
        ->and($channels[$old->id]['kinds'])->toBe([]);
});

it('says so when the plan has no inbox, and reads nothing', function () {
    $this->withInbox($this->team, false);
    ($this->thread)();

    $this->withoutVite()->get($this->base)->assertOk()->assertInertia(fn (Assert $page) => $page
        ->component('inbox')
        ->where('locked', true)
        ->missing('channels'));

    $this->getJson($this->base.'/threads')->assertStatus(402)->assertJsonPath('code', 'feature_not_in_plan');
    $this->postJson($this->base.'/threads/'.InboxThread::query()->sole()->id.'/replies', ['text' => 'Hi'])->assertStatus(402);
});

it('lists threads newest first, with every filter and a cursor', function () {
    $location = $this->googleLocation($this->team);
    $older = ($this->thread)(['last_message_at' => now()->subHours(3), 'unread_count' => 0, 'participant' => ['name' => 'Ravi Kumar'], 'participant_search' => 'ravi kumar'], 'Do you deliver?');
    $newer = ($this->thread)(['last_message_at' => now()->subHour(), 'assignee_id' => $this->user->id, 'kind' => InboxKind::DirectMessage]);
    $done = ($this->thread)(['status' => ThreadStatus::Done, 'unread_count' => 0]);
    $review = InboxThread::factory()->on($location)->kind(InboxKind::Review)->create(['rating' => 2, 'last_message_at' => now()->subHours(2)]);
    // Another workspace's thread never shows.
    [, $other] = $this->workspace();
    InboxThread::factory()->on($this->facebookPage($other, ['external_id' => '999']))->create();

    $ids = fn (string $query = '') => $this->getJson($this->base.'/threads'.$query)->assertOk()->json('data.*.id');

    expect($ids())->toBe([$newer->id, $review->id, $older->id])
        ->and($ids('?status=done'))->toBe([$done->id])
        ->and($ids('?kind=review'))->toBe([$review->id])
        ->and($ids('?kind=dm'))->toBe([$newer->id])
        ->and($ids("?channel={$location->id}"))->toBe([$review->id])
        ->and($ids('?assignee=me'))->toBe([$newer->id])
        ->and($ids('?assignee=none'))->toBe([$review->id, $older->id])
        ->and($ids('?unread=1'))->toBe([$newer->id, $review->id])
        // Search: the person's name, and the text of a message.
        ->and($ids('?q=RAVI'))->toBe([$older->id])
        ->and($ids('?q=deliver'))->toBe([$older->id])
        ->and($ids('?q=100%25'))->toBe([]);

    $first = $this->getJson($this->base.'/threads?status=open')->assertOk();

    $first->assertJsonPath('counts', ['open' => 3, 'unread' => 2, 'mine' => 1, 'snoozed' => 0])
        ->assertJsonPath('next', null)
        ->assertJsonPath('data.1.rating', 2)
        ->assertJsonPath('data.1.channel.platform', 'google_business')
        ->assertJsonPath('data.0.assignee.id', $this->user->id)
        ->assertJsonPath('data.0.unread', true);
});

it('pages through a long list without repeating or skipping a thread', function () {
    foreach (range(1, 35) as $minute) {
        InboxThread::factory()->on($this->page)->create(['last_message_at' => now()->subMinutes($minute > 20 ? 20 : $minute)]);
    }

    $first = $this->getJson($this->base.'/threads')->assertOk();
    $second = $this->getJson($this->base.'/threads?before='.urlencode($first->json('next')))->assertOk();

    expect($first->json('data'))->toHaveCount(30)
        ->and($second->json('data'))->toHaveCount(5)
        ->and($second->json('next'))->toBeNull()
        ->and(array_unique([...$first->json('data.*.id'), ...$second->json('data.*.id')]))->toHaveCount(35);
});

it('opens one conversation with its messages and notes in one stream', function () {
    $thread = ($this->thread)(['external_post_id' => '111_900', 'external_post_url' => 'https://www.facebook.com/111/posts/900', 'post_excerpt' => 'Fresh sourdough today', 'last_message_at' => now()->subMinutes(10)]);
    InboxMessage::factory()->in($thread)->outbound()->create(['body' => 'We open at 7.', 'sent_by' => $this->user->id, 'sent_at' => now()->subMinutes(5)]);
    InboxNote::query()->create(['team_id' => $this->team->id, 'thread_id' => $thread->id, 'author_id' => $this->user->id, 'body' => 'Regular customer.']);

    $response = $this->getJson("{$this->base}/threads/{$thread->id}")->assertOk();

    $response->assertJsonPath('thread.id', $thread->id)
        ->assertJsonPath('thread.subject.excerpt', 'Fresh sourdough today')
        ->assertJsonPath('thread.actions', ['reply', 'like', 'hide', 'delete'])
        ->assertJsonPath('thread.can_reply', true)
        ->assertJsonPath('thread.platform_name', 'Facebook')
        ->assertJsonPath('messages.0.type', 'inbound')
        ->assertJsonPath('messages.0.actions', ['like', 'hide', 'delete'])
        ->assertJsonPath('messages.1.type', 'outbound')
        ->assertJsonPath('messages.1.author.name', $this->user->name)
        // Our own reply can be deleted, not liked or hidden.
        ->assertJsonPath('messages.1.actions', ['delete'])
        ->assertJsonPath('messages.2.type', 'note')
        ->assertJsonPath('messages.2.text', 'Regular customer.')
        ->assertJsonPath('participant_threads', 1);

    // Not this workspace's thread, and not a thread at all.
    [, $other] = $this->workspace();
    $foreign = InboxThread::factory()->on($this->facebookPage($other, ['external_id' => '999']))->create();

    $this->getJson("{$this->base}/threads/{$foreign->id}")->assertNotFound();
    $this->getJson("{$this->base}/threads/nope")->assertNotFound();
});

it('sends a reply through a job and shows it as sent', function () {
    $thread = ($this->thread)();
    $saved = SavedReply::query()->create(['team_id' => $this->team->id, 'title' => 'Hours', 'body' => 'We open at 7.']);

    Http::fake(["graph.facebook.com/v27.0/{$thread->external_thread_id}/comments" => Http::response(['id' => '900_9'])]);

    $response = $this->postJson("{$this->base}/threads/{$thread->id}/replies", ['text' => ' We open at 7. ', 'mark_done' => true, 'saved_reply_id' => $saved->id])->assertCreated();

    $response->assertJsonPath('message.type', 'outbound')
        ->assertJsonPath('message.status', 'sent')
        ->assertJsonPath('message.text', 'We open at 7.')
        ->assertJsonPath('message.author.name', $this->user->name)
        ->assertJsonPath('thread.status', 'done')
        ->assertJsonPath('thread.unread', false);

    $message = InboxMessage::query()->where('direction', 'out')->sole();

    expect($message->external_id)->toBe('900_9')
        ->and($message->sent_by)->toBe($this->user->id)
        ->and($message->sent_via)->toBe('web')
        ->and($thread->refresh()->message_count)->toBe(2)
        ->and($thread->last_message_preview)->toBe('We open at 7.')
        ->and($saved->refresh()->usage_count)->toBe(1)
        ->and($this->requestsTo('/comments', 'POST')[0]->data()['message'])->toBe('We open at 7.');
});

it('marks a reply the platform refused as failed, and sends it again on Retry', function () {
    Event::fake([ReplyFailed::class]);
    $thread = ($this->thread)();

    Http::fake(["graph.facebook.com/v27.0/{$thread->external_thread_id}/comments" => Http::sequence()
        ->push(['error' => ['code' => 368, 'message' => 'Blocked']], 400)
        ->push(['id' => '900_9'])]);

    $failed = $this->postJson("{$this->base}/threads/{$thread->id}/replies", ['text' => 'Hello'])->assertCreated();

    $failed->assertJsonPath('message.status', 'failed')->assertJsonPath('message.error.class', 'permanent');
    Event::assertDispatched(ReplyFailed::class);

    $id = $failed->json('message.id');

    $this->postJson("{$this->base}/threads/{$thread->id}/messages/{$id}/retry")->assertOk()->assertJsonPath('message.status', 'sent');
    // Only a failed reply can be sent again.
    $this->postJson("{$this->base}/threads/{$thread->id}/messages/{$id}/retry")->assertStatus(409)->assertJsonPath('code', 'not_failed');

    expect(InboxMessage::query()->where('direction', 'out')->count())->toBe(1)
        ->and($this->requestsTo('/comments', 'POST'))->toHaveCount(2);
});

it('keeps the echo of a reply from becoming a second message', function () {
    $thread = ($this->thread)();
    Queue::fake();

    $id = $this->postJson("{$this->base}/threads/{$thread->id}/replies", ['text' => 'Hello'])->assertCreated()->assertJsonPath('message.status', 'sending')->json('message.id');

    // The webhook echo arrives before the job stored the platform's answer.
    app(IngestInboxItems::class)->handle($this->page, [new InboxItem(
        InboxKind::Comment, '900_9', CarbonImmutable::now(), 'Hello', fromSelf: true, threadExternalId: $thread->external_thread_id, parentExternalId: $thread->external_thread_id,
    )]);

    expect(InboxMessage::query()->where('direction', 'out')->sole()->id)->toBe($id)
        ->and(InboxMessage::query()->whereKey($id)->value('external_id'))->toBe('900_9');
});

it('refuses a reply that cannot be delivered, with the reason', function () {
    $closed = ($this->thread)(['kind' => InboxKind::DirectMessage, 'reply_window_ends_at' => now()->subHour()]);
    $review = InboxThread::factory()->on($this->page)->kind(InboxKind::Review)->create();
    $open = ($this->thread)();

    $this->postJson("{$this->base}/threads/{$closed->id}/replies", ['text' => 'Hi'])->assertStatus(409)->assertJsonPath('code', 'reply_window_closed');
    $this->getJson("{$this->base}/threads/{$closed->id}")->assertJsonPath('thread.can_reply', false)->assertJsonPath('thread.reply_blocked.code', 'reply_window_closed');
    // Facebook has no reviews in its manifest.
    $this->postJson("{$this->base}/threads/{$review->id}/replies", ['text' => 'Hi'])->assertStatus(422)->assertJsonPath('code', 'capability_not_supported');
    $this->postJson("{$this->base}/threads/{$open->id}/replies", ['text' => str_repeat('a', 8001)])->assertStatus(422)->assertJsonPath('code', 'validation_failed');
    $this->postJson("{$this->base}/threads/{$open->id}/replies", ['text' => '   '])->assertStatus(422);

    $this->page->forceFill(['status' => ChannelStatus::ReconnectRequired])->save();
    $this->postJson("{$this->base}/threads/{$open->id}/replies", ['text' => 'Hi'])->assertStatus(409)->assertJsonPath('code', 'channel_reconnect_required');

    expect(InboxMessage::query()->where('direction', 'out')->count())->toBe(0);
});

it('writes an internal note that never reaches a platform', function () {
    $thread = ($this->thread)();

    $this->postJson("{$this->base}/threads/{$thread->id}/notes", ['text' => 'Call her back on Monday.'])
        ->assertCreated()
        ->assertJsonPath('message.type', 'note')
        ->assertJsonPath('message.author.name', $this->user->name);

    expect(InboxNote::query()->sole()->body)->toBe('Call her back on Monday.')
        ->and(InboxMessage::query()->where('direction', 'out')->count())->toBe(0);

    Http::assertNothingSent();
});

it('likes, hides and deletes a message on the platform, and puts it back when the platform refuses', function () {
    $thread = ($this->thread)();
    $message = InboxMessage::query()->where('thread_id', $thread->id)->sole();
    $url = "{$this->base}/threads/{$thread->id}/messages/{$message->id}/actions";

    // Like and hide are accepted; the delete is refused.
    Http::fake(fn ($request) => $request->method() === 'DELETE'
        ? Http::response(['error' => ['code' => 100, 'message' => 'Cannot delete this comment']], 400)
        : Http::response(['success' => true]));

    $this->postJson($url, ['action' => 'like'])->assertOk()->assertJsonPath('message.liked', true);
    $this->postJson($url, ['action' => 'hide'])->assertOk()->assertJsonPath('message.hidden', true);

    // Refused: the message is back, with the platform's reason on it.
    $this->postJson($url, ['action' => 'delete'])->assertOk()
        ->assertJsonPath('message.removed', false)
        ->assertJsonPath('message.action_error', 'Facebook refused the request: Cannot delete this comment.');

    expect(auditEntry('inbox.message.deleted'))->not->toBeNull();

    $this->postJson($url, ['action' => 'explode'])->assertStatus(422);

    // A review cannot be liked: the platform's manifest does not offer it.
    $location = $this->googleLocation($this->team);
    $review = InboxThread::factory()->on($location)->kind(InboxKind::Review)->create();
    $text = InboxMessage::factory()->in($review)->create();

    $this->postJson("{$this->base}/threads/{$review->id}/messages/{$text->id}/actions", ['action' => 'like'])->assertStatus(422)->assertJsonPath('code', 'capability_not_supported');
    // Only the owner's own answer can be deleted there.
    $this->postJson("{$this->base}/threads/{$review->id}/messages/{$text->id}/actions", ['action' => 'delete'])->assertStatus(422);
});

it('assigns, marks done and reads a thread, and records it', function () {
    $thread = ($this->thread)();
    $editor = ($this->member)(TeamRole::Editor);

    $this->patchJson("{$this->base}/threads/{$thread->id}", ['assignee_id' => $editor->id])->assertOk()->assertJsonPath('thread.assignee.id', $editor->id);
    $this->patchJson("{$this->base}/threads/{$thread->id}", ['status' => 'done'])->assertOk()->assertJsonPath('thread.status', 'done')->assertJsonPath('thread.unread', false);
    $this->patchJson("{$this->base}/threads/{$thread->id}", ['status' => 'open', 'assignee_id' => null])->assertOk()->assertJsonPath('thread.assignee', null);

    expect(auditEntry('inbox.thread.assigned')->team_id)->toBe($this->team->id)
        ->and(auditEntry('inbox.thread.status_changed'))->not->toBeNull();

    // Someone outside the workspace cannot be given a thread.
    $this->patchJson("{$this->base}/threads/{$thread->id}", ['assignee_id' => User::factory()->create()->id])->assertStatus(422)->assertJsonPath('code', 'unknown_reference');
    $this->patchJson("{$this->base}/threads/{$thread->id}", ['status' => 'snoozed'])->assertStatus(422);

    $thread->forceFill(['unread_count' => 2])->save();
    $this->postJson("{$this->base}/threads/{$thread->id}/read")->assertOk();

    expect($thread->refresh()->unread_count)->toBe(0);
});

it('lets each role do what the permission matrix says', function () {
    $thread = ($this->thread)();
    $taken = ($this->thread)(['assignee_id' => $this->user->id]);

    // Viewer: looks, and that is all. Looking does not clear "unread" for the team.
    $viewer = ($this->member)(TeamRole::Viewer);
    $this->actingAs($viewer);

    $this->getJson("{$this->base}/threads")->assertOk();
    $this->postJson("{$this->base}/threads/{$thread->id}/read")->assertOk();
    $this->postJson("{$this->base}/threads/{$thread->id}/replies", ['text' => 'Hi'])->assertForbidden();
    $this->postJson("{$this->base}/threads/{$thread->id}/notes", ['text' => 'Hi'])->assertForbidden();
    $this->patchJson("{$this->base}/threads/{$thread->id}", ['status' => 'done'])->assertForbidden();
    $this->postJson("{$this->base}/saved-replies", ['title' => 'Hours', 'body' => 'We open at 7.'])->assertForbidden();

    expect($thread->refresh()->unread_count)->toBe(1);

    // Contributor: notes, takes what nobody has, and works on their own.
    $contributor = ($this->member)(TeamRole::Contributor);
    $this->actingAs($contributor);

    $this->postJson("{$this->base}/threads/{$thread->id}/notes", ['text' => 'I will take this.'])->assertCreated();
    $this->postJson("{$this->base}/threads/{$thread->id}/replies", ['text' => 'Hi'])->assertForbidden();
    $this->patchJson("{$this->base}/threads/{$thread->id}", ['status' => 'done'])->assertForbidden();
    $this->patchJson("{$this->base}/threads/{$taken->id}", ['assignee_id' => $contributor->id])->assertForbidden();
    $this->patchJson("{$this->base}/threads/{$thread->id}", ['assignee_id' => $this->user->id])->assertForbidden();
    $this->patchJson("{$this->base}/threads/{$thread->id}", ['assignee_id' => $contributor->id, 'status' => 'done'])->assertOk()->assertJsonPath('thread.status', 'done');
    $this->patchJson("{$this->base}/threads/{$thread->id}", ['assignee_id' => null])->assertOk();

    // Editor: everything in the inbox.
    $this->actingAs(($this->member)(TeamRole::Editor));
    Queue::fake();

    $this->postJson("{$this->base}/threads/{$thread->id}/replies", ['text' => 'Hi'])->assertCreated();
    $this->patchJson("{$this->base}/threads/{$taken->id}", ['assignee_id' => $contributor->id, 'status' => 'done'])->assertOk();
});

it('keeps saved replies per workspace, with unique titles', function () {
    $create = $this->postJson("{$this->base}/saved-replies", ['title' => 'Hours', 'body' => 'Hi {first_name}, we open at 7.'])->assertCreated();
    $id = $create->json('data.id');

    $this->postJson("{$this->base}/saved-replies", ['title' => 'hours', 'body' => 'Again'])->assertStatus(409)->assertJsonPath('code', 'already_exists');
    $this->putJson("{$this->base}/saved-replies/{$id}", ['title' => 'Opening hours', 'body' => 'We open at 7.'])->assertOk()->assertJsonPath('data.title', 'Opening hours');
    $this->getJson("{$this->base}/saved-replies")->assertOk()->assertJsonPath('data', [['id' => $id, 'title' => 'Opening hours', 'body' => 'We open at 7.', 'usage_count' => 0]]);

    expect(auditEntry('inbox.saved_reply.created'))->not->toBeNull();

    // Another workspace cannot see or touch it.
    [$stranger, $other] = $this->workspace();
    $this->withInbox($other);
    $this->actingAs($stranger);

    $this->getJson('/app/inbox/saved-replies')->assertOk()->assertJsonPath('data', []);
    $this->deleteJson("/app/inbox/saved-replies/{$id}")->assertNotFound();
    $this->getJson("{$this->base}/saved-replies?workspace={$this->team->slug}")->assertForbidden();

    $this->actingAs($this->user);
    $this->deleteJson("{$this->base}/saved-replies/{$id}")->assertNoContent();

    expect(SavedReply::query()->count())->toBe(0);
});

it('asks every channel of the workspace again on Refresh', function () {
    Queue::fake();
    [, $other] = $this->workspace();
    $this->withInbox($other);
    $this->facebookPage($other, ['external_id' => '999']);

    $this->postJson("{$this->base}/sync")->assertOk()->assertJsonPath('queued', 2);

    Queue::assertPushed(SyncInboxJob::class, 2);
    Queue::assertPushed(fn (SyncInboxJob $job) => $job->channelId === $this->page->id);
});
