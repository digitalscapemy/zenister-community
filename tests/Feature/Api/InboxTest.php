<?php

use App\Api\ApiScope;
use App\Api\PublicId;
use App\Enums\TeamRole;
use App\Jobs\Inbox\SendInboxReplyJob;
use App\Jobs\Inbox\SyncInboxJob;
use App\Models\InboxMessage;
use App\Models\InboxNote;
use App\Models\InboxThread;
use App\Models\SavedReply;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Tests\Feature\Api\Support\UsesApi;
use Tests\Feature\Inbox\Support\UsesInbox;
use Tests\Feature\Posts\Support\RealChannels;

uses(UsesApi::class, RealChannels::class, UsesInbox::class);

/*
| The inbox through the public API (docs/API.md 4.10): threads, messages,
| replies, notes, assign and status, saved replies.
*/

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2026-11-18 02:00:00', 'UTC'));
    Http::preventStrayRequests();
    Queue::fake([SendInboxReplyJob::class]);

    [$this->user, $this->team] = $this->workspace();
    $this->withInbox($this->team);
    $this->allowApi($this->team);

    $this->page = $this->facebookPage($this->team);
    $this->key = $this->apiKey($this->user, $this->team);
    $this->test = $this->apiKey($this->user, $this->team, live: false);

    $this->thread = fn (array $attributes = [], string $body = 'What time do you open?') => tap(
        InboxThread::factory()->on($this->page)->create(['last_message_preview' => $body, ...$attributes]),
        fn (InboxThread $thread) => InboxMessage::factory()->in($thread)->create(['external_id' => $thread->external_thread_id, 'body' => $body, 'sent_at' => $thread->last_message_at]),
    );

    $this->thrId = fn (InboxThread $thread) => PublicId::encode(PublicId::THREAD, $thread->id);
    $this->memId = fn (int $id) => PublicId::encode(PublicId::MEMBER, $id);
});

it('lists threads newest first, filters them and pages with a cursor', function () {
    $old = ($this->thread)(['last_message_at' => now()->subHours(3)], 'Oldest');
    $mid = ($this->thread)(['last_message_at' => now()->subHours(2), 'assignee_id' => $this->user->id, 'unread_count' => 0], 'Middle');
    $new = ($this->thread)(['last_message_at' => now()->subHour()], 'Newest');
    ($this->thread)(['status' => 'done', 'unread_count' => 0], 'Finished');

    $first = $this->api($this->key, 'GET', 'threads?limit=2')
        ->assertOk()
        ->assertJsonCount(2, 'data')
        ->assertJsonPath('data.0.id', ($this->thrId)($new))
        ->assertJsonPath('data.0.channel_id', $this->chId($this->page->id))
        ->assertJsonPath('data.0.platform', 'facebook')
        ->assertJsonPath('data.0.kind', 'comment')
        ->assertJsonPath('data.0.status', 'open')
        ->assertJsonPath('data.0.unread', true)
        ->assertJsonPath('data.0.assignee_member_id', null)
        ->assertJsonPath('data.0.last_message_preview', 'Newest')
        ->assertJsonPath('data.0.last_message_at', '2026-11-18T01:00:00Z')
        ->assertJsonPath('data.1.id', ($this->thrId)($mid))
        ->assertJsonPath('data.1.assignee_member_id', ($this->memId)($this->user->id));

    $cursor = $first->json('next_cursor');

    $this->api($this->key, 'GET', 'threads?limit=2&cursor='.urlencode($cursor))
        ->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', ($this->thrId)($old))->assertJsonPath('next_cursor', null);

    // A cursor belongs to its filters.
    $this->api($this->key, 'GET', 'threads?limit=2&status=done&cursor='.urlencode($cursor))->assertStatus(400)->assertJsonPath('code', 'invalid_cursor');
    $this->api($this->key, 'GET', 'threads?cursor=nonsense')->assertStatus(400)->assertJsonPath('code', 'invalid_cursor');

    $this->api($this->key, 'GET', 'threads?status=done')->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.last_message_preview', 'Finished');
    $this->api($this->key, 'GET', 'threads?unread=true')->assertOk()->assertJsonCount(2, 'data');
    $this->api($this->key, 'GET', 'threads?assignee_member_id=none')->assertOk()->assertJsonCount(2, 'data');
    $this->api($this->key, 'GET', 'threads?assignee_member_id='.($this->memId)($this->user->id))->assertOk()->assertJsonCount(1, 'data');
    $this->api($this->key, 'GET', 'threads?q=middle')->assertOk()->assertJsonCount(1, 'data');
    $this->api($this->key, 'GET', 'threads?channel_id=ch_nope')->assertOk()->assertJsonCount(0, 'data');
    $this->api($this->key, 'GET', 'threads?kind=email')->assertUnprocessable()->assertJsonPath('errors.0.field', 'kind');
    $this->api($this->key, 'GET', 'threads?page=2')->assertUnprocessable()->assertJsonPath('errors.0.code', 'unknown_field');
});

it('shows one thread and its messages and notes in one stream', function () {
    $thread = ($this->thread)();
    InboxMessage::factory()->in($thread)->outbound()->create(['body' => 'At eight.', 'sent_by' => $this->user->id, 'sent_via' => 'web', 'sent_at' => now()->addMinute()]);
    InboxNote::query()->create(['team_id' => $this->team->id, 'thread_id' => $thread->id, 'author_id' => $this->user->id, 'body' => 'A regular.']);

    $id = ($this->thrId)($thread);

    $this->api($this->key, 'GET', "threads/{$id}")
        ->assertOk()
        ->assertJsonPath('id', $id)
        ->assertJsonPath('message_count', 1)
        ->assertJsonStructure(['participant' => ['name', 'handle'], 'capabilities', 'reply_blocked', 'subject', 'created_at', 'updated_at']);

    $this->api($this->key, 'GET', "threads/{$id}/messages")
        ->assertOk()
        ->assertJsonCount(3, 'data')
        ->assertJsonPath('data.0.kind', 'outbound')
        ->assertJsonPath('data.0.text', 'At eight.')
        ->assertJsonPath('data.0.author.type', 'member')
        ->assertJsonPath('data.0.author.member_id', ($this->memId)($this->user->id))
        ->assertJsonPath('data.0.status', 'sent')
        ->assertJsonPath('data.0.thread_id', $id);

    $this->api($this->key, 'GET', "threads/{$id}/messages?kind=note")
        ->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.kind', 'note')->assertJsonPath('data.0.text', 'A regular.');

    $page = $this->api($this->key, 'GET', "threads/{$id}/messages?sort=sent_at&limit=2")
        ->assertOk()->assertJsonCount(2, 'data')->assertJsonPath('data.0.kind', 'inbound')->assertJsonPath('data.0.author.type', 'participant');

    $this->api($this->key, 'GET', "threads/{$id}/messages?sort=sent_at&limit=2&cursor=".urlencode($page->json('next_cursor')))
        ->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('next_cursor', null);
});

it('replies on the platform through the reply action, with a saved reply too', function () {
    $thread = ($this->thread)();
    $id = ($this->thrId)($thread);

    $this->api($this->key, 'POST', "threads/{$id}/messages", ['text' => 'We open at eight.', 'set_status' => 'done'])
        ->assertCreated()
        ->assertJsonPath('kind', 'outbound')
        ->assertJsonPath('text', 'We open at eight.')
        ->assertJsonPath('status', 'sending')
        ->assertJsonPath('via', 'api')
        ->assertJsonPath('author.member_id', ($this->memId)($this->user->id));

    Queue::assertPushed(SendInboxReplyJob::class, 1);

    expect($thread->fresh()->status->value)->toBe('done');

    $saved = SavedReply::query()->create(['team_id' => $this->team->id, 'created_by' => $this->user->id, 'title' => 'Hours', 'body' => 'Every day, 8 to 10.']);

    $this->api($this->key, 'POST', "threads/{$id}/messages", ['saved_reply_id' => PublicId::encode(PublicId::SAVED_REPLY, $saved->id)])
        ->assertCreated()->assertJsonPath('text', 'Every day, 8 to 10.');

    expect($saved->fresh()->usage_count)->toBe(1);

    $this->api($this->key, 'POST', "threads/{$id}/messages", [])->assertUnprocessable()->assertJsonPath('errors.0.field', 'text');
    $this->api($this->key, 'POST', "threads/{$id}/messages", ['saved_reply_id' => 'rep_nope'])->assertUnprocessable()->assertJsonPath('errors.0.code', 'unknown_reference');
    $this->api($this->key, 'POST', "threads/{$id}/messages", ['text' => 'x', 'media' => []])->assertUnprocessable()->assertJsonPath('errors.0.code', 'unknown_field');

    Queue::assertPushed(SendInboxReplyJob::class, 2);
});

it('says which message a reply answers and replies under the one named', function () {
    $thread = ($this->thread)();
    $id = ($this->thrId)($thread);
    $first = InboxMessage::factory()->in($thread)->create(['external_id' => 'c1', 'sent_at' => now()->subHour()]);
    InboxMessage::factory()->in($thread)->create(['external_id' => 'c2', 'parent_external_id' => 'c1', 'sent_at' => now()->subMinute()]);

    $this->api($this->key, 'GET', "threads/{$id}/messages?sort=sent_at&kind=inbound")
        ->assertOk()
        ->assertJsonPath('data.0.in_reply_to_platform_message_id', null)
        ->assertJsonPath('data.1.platform_message_id', 'c2')
        ->assertJsonPath('data.1.in_reply_to_platform_message_id', 'c1');

    $this->api($this->key, 'POST', "threads/{$id}/messages", ['text' => 'At eight.', 'reply_to_message_id' => PublicId::encode(PublicId::MESSAGE, $first->id)])->assertCreated();

    expect(InboxMessage::query()->where('direction', InboxMessage::OUT)->sole()->parent_external_id)->toBe('c1');

    $this->api($this->key, 'POST', "threads/{$id}/messages", ['text' => 'x', 'reply_to_message_id' => 'msg_nope'])->assertUnprocessable();
});

it('writes a note, assigns, changes the status and marks a thread read', function () {
    $thread = ($this->thread)();
    $id = ($this->thrId)($thread);
    $editor = $this->member($this->team, TeamRole::Editor);

    $this->api($this->key, 'POST', "threads/{$id}/notes", ['text' => 'Asked twice already.'])
        ->assertCreated()->assertJsonPath('kind', 'note')->assertJsonPath('status', 'sent')->assertJsonPath('author.type', 'member');

    $this->api($this->key, 'PATCH', "threads/{$id}", ['assignee_member_id' => ($this->memId)($editor->id), 'unread' => false])
        ->assertOk()
        ->assertJsonPath('assignee_member_id', ($this->memId)($editor->id))
        ->assertJsonPath('unread', false)
        ->assertJsonPath('status', 'open');

    $this->api($this->key, 'PATCH', "threads/{$id}", ['status' => 'done', 'assignee_member_id' => null])
        ->assertOk()->assertJsonPath('status', 'done')->assertJsonPath('assignee_member_id', null);

    $this->api($this->key, 'PATCH', "threads/{$id}", ['unread' => true])->assertUnprocessable()->assertJsonPath('errors.0.field', 'unread');
    $this->api($this->key, 'PATCH', "threads/{$id}", ['assignee_member_id' => 'mem_zzzz'])->assertUnprocessable()->assertJsonPath('errors.0.code', 'unknown_reference');
    $this->api($this->key, 'PATCH', "threads/{$id}", ['status' => 'archived'])->assertUnprocessable();

    expect(InboxNote::query()->count())->toBe(1);
    Queue::assertNothingPushed();
});

it('manages saved replies', function () {
    $id = $this->api($this->key, 'POST', 'saved_replies', ['title' => 'Hours', 'text' => 'Every day, 8 to 10.'])
        ->assertCreated()->assertJsonPath('title', 'Hours')->assertJsonPath('text', 'Every day, 8 to 10.')->assertJsonPath('usage_count', 0)->json('id');

    $this->api($this->key, 'POST', 'saved_replies', ['title' => 'hours', 'text' => 'Again'])->assertConflict()->assertJsonPath('code', 'already_exists');
    $this->api($this->key, 'POST', 'saved_replies', ['title' => 'Thanks', 'text' => 'Thank you!'])->assertCreated();

    $this->api($this->key, 'GET', 'saved_replies')->assertOk()->assertJsonCount(2, 'data')->assertJsonPath('data.0.id', $id)->assertJsonPath('next_cursor', null);
    $this->api($this->key, 'GET', 'saved_replies?q=thank')->assertOk()->assertJsonCount(1, 'data');

    $this->api($this->key, 'DELETE', "saved_replies/{$id}")->assertNoContent();
    $this->api($this->key, 'DELETE', "saved_replies/{$id}")->assertNotFound();

    expect(SavedReply::query()->count())->toBe(1);
});

it('answers 402 on every inbox endpoint when the plan has no inbox', function () {
    $thread = ($this->thread)();
    $id = ($this->thrId)($thread);
    $this->withInbox($this->team, false);
    $this->allowApi($this->team);

    foreach ([['GET', 'threads'], ['GET', "threads/{$id}"], ['GET', "threads/{$id}/messages"], ['PATCH', "threads/{$id}"], ['POST', "threads/{$id}/messages"], ['POST', "threads/{$id}/notes"], ['GET', 'saved_replies'], ['POST', 'saved_replies']] as [$method, $path]) {
        $this->api($this->key, $method, $path, $method === 'GET' ? [] : ['text' => 'Hello'])
            ->assertStatus(402)
            ->assertJsonPath('code', 'feature_not_in_plan')
            ->assertJsonPath('feature', 'inbox');
    }

    Queue::assertNothingPushed();
    expect(InboxNote::query()->count())->toBe(0);
});

it('refuses a key without the inbox scopes', function () {
    $id = ($this->thrId)(($this->thread)());
    $posts = $this->apiKey($this->user, $this->team, [ApiScope::PostsRead, ApiScope::PostsWrite]);
    $read = $this->apiKey($this->user, $this->team, [ApiScope::InboxRead]);

    $this->api($posts, 'GET', 'threads')->assertForbidden()->assertJsonPath('code', 'insufficient_scope')->assertJsonPath('required_scope', 'inbox:read');
    $this->api($posts, 'GET', 'saved_replies')->assertForbidden()->assertJsonPath('required_scope', 'inbox:read');

    $this->api($read, 'GET', "threads/{$id}")->assertOk();

    foreach ([['PATCH', "threads/{$id}", ['status' => 'done']], ['POST', "threads/{$id}/messages", ['text' => 'Hi']], ['POST', "threads/{$id}/notes", ['text' => 'Hi']], ['POST', 'saved_replies', ['title' => 'a', 'text' => 'b']]] as [$method, $path, $data]) {
        $this->api($read, $method, $path, $data)->assertForbidden()->assertJsonPath('code', 'insufficient_scope')->assertJsonPath('required_scope', 'inbox:write');
    }

    Queue::assertNothingPushed();
});

it('never lets a key do more in the inbox than the role of its member', function () {
    $thread = ($this->thread)();
    $id = ($this->thrId)($thread);

    // A viewer sees the inbox and changes nothing in it, marking as read included.
    $viewer = $this->apiKey($this->member($this->team, TeamRole::Viewer), $this->team);

    $this->api($viewer, 'GET', 'threads')->assertOk()->assertJsonCount(1, 'data');

    foreach ([['PATCH', "threads/{$id}", ['unread' => false]], ['PATCH', "threads/{$id}", ['status' => 'done']], ['POST', "threads/{$id}/messages", ['text' => 'Hi']], ['POST', "threads/{$id}/notes", ['text' => 'Hi']], ['POST', 'saved_replies', ['title' => 'a', 'text' => 'b']]] as [$method, $path, $data]) {
        $this->api($viewer, $method, $path, $data)->assertForbidden()->assertJsonPath('code', 'role_forbidden');
    }

    expect($thread->fresh()->unread_count)->toBe(1)->and($thread->fresh()->status->value)->toBe('open');

    // A contributor notes, takes a thread for themselves and reads it, but does not reply or hand it to others.
    $contributorUser = $this->member($this->team, TeamRole::Contributor);
    $contributor = $this->apiKey($contributorUser, $this->team);

    $this->api($contributor, 'POST', "threads/{$id}/notes", ['text' => 'Mine.'])->assertCreated();
    $this->api($contributor, 'POST', "threads/{$id}/messages", ['text' => 'Hi'])->assertForbidden()->assertJsonPath('code', 'role_forbidden')->assertJsonPath('required_role', 'editor');
    $this->api($contributor, 'POST', 'saved_replies', ['title' => 'a', 'text' => 'b'])->assertForbidden()->assertJsonPath('code', 'role_forbidden');
    $this->api($contributor, 'PATCH', "threads/{$id}", ['assignee_member_id' => ($this->memId)($this->user->id)])->assertForbidden()->assertJsonPath('code', 'role_forbidden');
    $this->api($contributor, 'PATCH', "threads/{$id}", ['status' => 'done'])->assertForbidden()->assertJsonPath('code', 'role_forbidden');

    $this->api($contributor, 'PATCH', "threads/{$id}", ['assignee_member_id' => ($this->memId)($contributorUser->id), 'unread' => false])
        ->assertOk()->assertJsonPath('unread', false);

    Queue::assertNothingPushed();
});

it('lets a test key read the inbox and never reply, note or change anything', function () {
    $thread = ($this->thread)();
    $id = ($this->thrId)($thread);
    $saved = SavedReply::query()->create(['team_id' => $this->team->id, 'created_by' => $this->user->id, 'title' => 'Hours', 'body' => 'Every day.']);

    $this->api($this->test, 'GET', 'threads')->assertOk()->assertJsonCount(1, 'data');
    $this->api($this->test, 'GET', "threads/{$id}/messages")->assertOk()->assertJsonCount(1, 'data');
    $this->api($this->test, 'GET', 'saved_replies')->assertOk()->assertJsonCount(1, 'data');

    foreach ([
        ['POST', "threads/{$id}/messages", ['text' => 'A real reply']],
        ['POST', "threads/{$id}/notes", ['text' => 'A note']],
        ['PATCH', "threads/{$id}", ['status' => 'done']],
        ['PATCH', "threads/{$id}", ['unread' => false]],
        ['POST', 'saved_replies', ['title' => 'a', 'text' => 'b']],
        ['DELETE', 'saved_replies/'.PublicId::encode(PublicId::SAVED_REPLY, $saved->id), []],
    ] as [$method, $path, $data]) {
        $this->api($this->test, $method, $path, $data)->assertForbidden()->assertJsonPath('code', 'live_key_required');
    }

    Queue::assertNothingPushed();
    Http::assertNothingSent();

    expect(InboxMessage::query()->where('direction', InboxMessage::OUT)->count())->toBe(0)
        ->and(InboxNote::query()->count())->toBe(0)
        ->and(SavedReply::query()->count())->toBe(1)
        ->and($thread->fresh()->unread_count)->toBe(1)
        ->and($thread->fresh()->status->value)->toBe('open');
});

it('does not show or change a thread of another workspace', function () {
    $id = ($this->thrId)(($this->thread)());

    [$stranger, $other] = $this->workspace();
    $this->withInbox($other);
    $this->allowApi($other);
    $key = $this->apiKey($stranger, $other);

    $this->api($key, 'GET', 'threads')->assertOk()->assertJsonCount(0, 'data');
    $this->api($key, 'GET', "threads/{$id}")->assertNotFound()->assertJsonPath('code', 'resource_not_found');
    $this->api($key, 'GET', "threads/{$id}/messages")->assertNotFound();
    $this->api($key, 'PATCH', "threads/{$id}", ['status' => 'done'])->assertNotFound();
    $this->api($key, 'POST', "threads/{$id}/messages", ['text' => 'Hi'])->assertNotFound();
    $this->api($key, 'POST', "threads/{$id}/notes", ['text' => 'Hi'])->assertNotFound();

    Queue::assertNothingPushed();
});

/*
| POST /threads/sync
*/
it('pulls every channel, or one, now and only once every 30 seconds', function () {
    Queue::fake();
    $other = $this->instagramAccount($this->team);

    [, $stranger] = $this->workspace();
    $this->withInbox($stranger);
    $this->facebookPage($stranger, ['external_id' => '999']);

    $all = $this->api($this->key, 'POST', 'threads/sync')
        ->assertOk()
        ->assertJsonPath('channel_id', null)
        ->json('queued');

    expect($all)->toBeGreaterThan(2);
    Queue::assertPushed(SyncInboxJob::class, $all);
    Queue::assertNotPushed(SyncInboxJob::class, fn (SyncInboxJob $job) => ! in_array($job->channelId, [$this->page->id, $other->id], true));

    // Again at once: refused, with how long to wait.
    $this->api($this->key, 'POST', 'threads/sync')
        ->assertStatus(429)
        ->assertJsonPath('code', 'rate_limited')
        ->assertJsonPath('retry_after', 30)
        ->assertHeader('Retry-After', '30');

    Queue::assertPushed(SyncInboxJob::class, $all);

    // After the cooldown, one channel only, and a test key may ask.
    $this->travel(31)->seconds();
    $this->api($this->test, 'POST', 'threads/sync', ['channel_id' => $this->chId($this->page->id)])
        ->assertOk()
        ->assertJsonPath('queued', 2)
        ->assertJsonPath('channel_id', $this->chId($this->page->id));
});

it('refuses a sync for a channel of another workspace, without the scope or without the inbox in the plan', function () {
    Queue::fake();

    [$stranger, $other] = $this->workspace();
    $this->withInbox($other);
    $theirs = $this->facebookPage($other, ['external_id' => '999']);

    $this->api($this->key, 'POST', 'threads/sync', ['channel_id' => $this->chId($theirs->id)])->assertNotFound()->assertJsonPath('code', 'resource_not_found');
    $this->api($this->key, 'POST', 'threads/sync', ['channel_id' => 'nonsense'])->assertNotFound();

    $posts = $this->apiKey($this->user, $this->team, [ApiScope::PostsRead]);
    $this->api($posts, 'POST', 'threads/sync')->assertForbidden()->assertJsonPath('required_scope', 'inbox:read');

    $this->allowApi($other);
    $this->api($this->apiKey($stranger, $other), 'POST', 'threads/sync')->assertOk()->assertJsonPath('queued', 2);

    Queue::assertPushed(SyncInboxJob::class, 2);
    Queue::assertPushed(fn (SyncInboxJob $job) => $job->channelId === $theirs->id);

    $this->withInbox($this->team, false);
    $this->api($this->key, 'POST', 'threads/sync')->assertStatus(402)->assertJsonPath('code', 'feature_not_in_plan');

    Queue::assertPushed(SyncInboxJob::class, 2);
});
