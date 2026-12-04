<?php

use App\Actions\Inbox\IngestInboxItems;
use App\Connectors\Inbox\InboxAuthor;
use App\Connectors\Inbox\InboxItem;
use App\Connectors\Inbox\InboxKind;
use App\Enums\TeamRole;
use App\Inbox\InboxPresenter;
use App\Inbox\ThreadQueries;
use App\Inbox\ThreadStatus;
use App\Models\InboxMessage;
use App\Models\InboxThread;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Http;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Feature\Channels\ConnectsChannels;
use Tests\Feature\Inbox\Support\UsesInbox;
use Tests\Feature\Posts\Support\RealChannels;

uses(ConnectsChannels::class, RealChannels::class, UsesInbox::class);

/*
| Snooze, bulk actions, the unread badge of the navigation rail, and what
| the screen is told about attachments.
*/

beforeEach(function () {
    $this->freezeSecond();
    [$this->user, $this->team] = $this->workspace();
    $this->withInbox($this->team);
    $this->actingAs($this->user);
    Http::preventStrayRequests();

    $this->page = $this->facebookPage($this->team);
    $this->base = '/app/inbox';

    $this->thread = fn (array $attributes = []) => InboxThread::factory()->on($this->page)->create($attributes);

    $this->member = function (TeamRole $role): User {
        $user = User::factory()->create();
        $this->team->members()->attach($user, ['role' => $role->value]);
        $user->switchTeam($this->team);

        return $user->fresh();
    };

    $this->ids = fn (string $query = '') => array_column($this->getJson($this->base.'/threads'.$query)->assertOk()->json('data'), 'id');
});

/*
| Snooze
*/
it('snoozes a conversation out of Open and lists it under Snoozed', function () {
    $thread = ($this->thread)();
    $other = ($this->thread)();
    $until = CarbonImmutable::now()->addHours(3);

    $this->patchJson("{$this->base}/threads/{$thread->id}", ['snoozed_until' => $until->toIso8601String()])
        ->assertOk()
        ->assertJsonPath('thread.status', 'open')
        ->assertJsonPath('thread.snoozed_until', $until->toIso8601String())
        ->assertJsonPath('thread.unread', false);

    $thread->refresh();

    expect($thread->status)->toBe(ThreadStatus::Open)
        ->and($thread->isSnoozed())->toBeTrue()
        ->and($thread->snoozed_by)->toBe($this->user->id)
        ->and($thread->unread_count)->toBe(0)
        ->and(($this->ids)())->toBe([$other->id])
        ->and(($this->ids)('?status=snoozed'))->toBe([$thread->id])
        ->and(($this->ids)('?status=done'))->toBe([])
        ->and(auditEntry('inbox.thread.snoozed'))->not->toBeNull();

    $this->getJson($this->base.'/threads')->assertJsonPath('counts', ['open' => 1, 'unread' => 1, 'mine' => 0, 'snoozed' => 1]);
});

it('brings a snoozed conversation back by itself, unread until someone opens it', function () {
    $thread = ($this->thread)(['unread_count' => 0]);

    $this->patchJson("{$this->base}/threads/{$thread->id}", ['snoozed_until' => now()->addHour()->toIso8601String()])->assertOk();

    expect(ThreadQueries::unreadCount($this->team->id))->toBe(0);

    $this->travel(61)->minutes();

    expect(($this->ids)())->toBe([$thread->id])
        ->and(($this->ids)('?status=snoozed'))->toBe([])
        ->and(($this->ids)('?unread=1'))->toBe([$thread->id])
        ->and(ThreadQueries::unreadCount($this->team->id))->toBe(1);

    $this->getJson($this->base.'/threads')
        ->assertJsonPath('data.0.back_from_snooze', true)
        ->assertJsonPath('data.0.snoozed_until', null)
        ->assertJsonPath('data.0.unread', true);

    // Opening it reads it: the mark is gone.
    $this->postJson("{$this->base}/threads/{$thread->id}/read")->assertOk()->assertJsonPath('unread', 0);

    expect($thread->fresh()->snoozed_until)->toBeNull()
        ->and(($this->ids)('?unread=1'))->toBe([]);
});

it('brings a snoozed conversation back at once when the person writes again', function () {
    $thread = ($this->thread)(['kind' => InboxKind::DirectMessage, 'external_thread_id' => '7001', 'unread_count' => 0]);

    $this->patchJson("{$this->base}/threads/{$thread->id}", ['snoozed_until' => now()->addDays(2)->toIso8601String()])->assertOk();

    expect(($this->ids)())->toBe([]);

    app(IngestInboxItems::class)->handle($this->page, [
        new InboxItem(InboxKind::DirectMessage, 'm_9', CarbonImmutable::now(), 'Are you there?', new InboxAuthor('7001', 'Ravi'), threadExternalId: '7001'),
    ]);

    $thread->refresh();

    expect($thread->snoozed_until)->toBeNull()
        ->and($thread->snoozed_by)->toBeNull()
        ->and($thread->unread_count)->toBe(1)
        ->and(($this->ids)())->toBe([$thread->id]);
});

it('ends a snooze by hand, and when the conversation is marked done', function () {
    $woken = ($this->thread)();
    $done = ($this->thread)();

    foreach ([$woken, $done] as $thread) {
        $this->patchJson("{$this->base}/threads/{$thread->id}", ['snoozed_until' => now()->addDay()->toIso8601String()])->assertOk();
    }

    $this->patchJson("{$this->base}/threads/{$woken->id}", ['snoozed_until' => null])->assertOk()->assertJsonPath('thread.snoozed_until', null);
    $this->patchJson("{$this->base}/threads/{$done->id}", ['status' => 'done'])->assertOk()->assertJsonPath('thread.snoozed_until', null);

    expect($woken->fresh()->snoozed_until)->toBeNull()
        ->and($done->fresh()->snoozed_until)->toBeNull()
        ->and(($this->ids)())->toBe([$woken->id])
        ->and(($this->ids)('?status=done'))->toBe([$done->id]);
});

it('refuses a snooze in the past, too far ahead, or on a conversation that is done', function () {
    $thread = ($this->thread)();
    $done = ($this->thread)(['status' => ThreadStatus::Done]);

    $this->patchJson("{$this->base}/threads/{$thread->id}", ['snoozed_until' => now()->subMinute()->toIso8601String()])->assertStatus(422)->assertJsonPath('code', 'invalid_time');
    $this->patchJson("{$this->base}/threads/{$thread->id}", ['snoozed_until' => now()->addYears(2)->toIso8601String()])->assertStatus(422)->assertJsonPath('code', 'invalid_time');
    $this->patchJson("{$this->base}/threads/{$thread->id}", ['snoozed_until' => 'next week maybe'])->assertStatus(422);
    $this->patchJson("{$this->base}/threads/{$done->id}", ['snoozed_until' => now()->addHour()->toIso8601String()])->assertStatus(422)->assertJsonPath('code', 'invalid_state');

    expect($thread->fresh()->snoozed_until)->toBeNull();
});

it('lets a contributor snooze only a conversation of their own', function () {
    $contributor = ($this->member)(TeamRole::Contributor);
    $mine = ($this->thread)(['assignee_id' => $contributor->id]);
    $theirs = ($this->thread)(['assignee_id' => $this->user->id]);
    $until = now()->addHour()->toIso8601String();

    $this->actingAs($contributor);

    $this->patchJson("{$this->base}/threads/{$mine->id}", ['snoozed_until' => $until])->assertOk();
    $this->patchJson("{$this->base}/threads/{$theirs->id}", ['snoozed_until' => $until])->assertStatus(403);

    $this->actingAs(($this->member)(TeamRole::Viewer));

    $this->patchJson("{$this->base}/threads/{$mine->id}", ['snoozed_until' => null])->assertStatus(403);

    expect($mine->fresh()->isSnoozed())->toBeTrue()
        ->and($theirs->fresh()->isSnoozed())->toBeFalse();
});

/*
| Bulk actions
*/
it('marks many conversations done and opens them again in one request', function () {
    $threads = collect([($this->thread)(), ($this->thread)(), ($this->thread)()]);
    $left = ($this->thread)();
    $ids = $threads->pluck('id')->all();

    $response = $this->postJson($this->base.'/threads/bulk', ['ids' => $ids, 'action' => 'done'])->assertOk();

    expect(collect($response->json('data'))->pluck('status')->unique()->all())->toBe(['done'])
        ->and($response->json('failed'))->toBe([])
        ->and($response->json('counts.open'))->toBe(1)
        ->and(InboxThread::query()->where('status', 'done')->count())->toBe(3)
        ->and($left->fresh()->status)->toBe(ThreadStatus::Open);

    $this->postJson($this->base.'/threads/bulk', ['ids' => $ids, 'action' => 'open'])->assertOk()->assertJsonPath('counts.open', 4);

    expect(InboxThread::query()->where('status', 'open')->count())->toBe(4);
});

it('assigns, reads and snoozes many conversations at once', function () {
    $editor = ($this->member)(TeamRole::Editor);
    $ids = [($this->thread)()->id, ($this->thread)()->id];

    $this->actingAs($this->user);

    $this->postJson($this->base.'/threads/bulk', ['ids' => $ids, 'action' => 'assign', 'assignee_id' => $editor->id])
        ->assertOk()
        ->assertJsonPath('data.0.assignee.id', $editor->id);

    expect(InboxThread::query()->where('assignee_id', $editor->id)->count())->toBe(2)
        ->and(ThreadQueries::unreadCount($this->team->id))->toBe(2);

    $this->postJson($this->base.'/threads/bulk', ['ids' => $ids, 'action' => 'read'])->assertOk()->assertJsonPath('counts.unread', 0);

    expect(InboxThread::query()->sum('unread_count'))->toBe(0);

    $this->postJson($this->base.'/threads/bulk', ['ids' => $ids, 'action' => 'assign', 'assignee_id' => null])->assertOk();
    $this->postJson($this->base.'/threads/bulk', ['ids' => $ids, 'action' => 'snooze', 'snoozed_until' => now()->addDay()->toIso8601String()])
        ->assertOk()
        ->assertJsonPath('counts.snoozed', 2)
        ->assertJsonPath('counts.open', 0);

    expect(InboxThread::query()->whereNull('assignee_id')->count())->toBe(2);
});

it('changes what the member may change and says why the rest was left', function () {
    $contributor = ($this->member)(TeamRole::Contributor);
    $mine = ($this->thread)(['assignee_id' => $contributor->id]);
    $theirs = ($this->thread)(['assignee_id' => $this->user->id]);

    $this->actingAs($contributor);

    $response = $this->postJson($this->base.'/threads/bulk', ['ids' => [$mine->id, $theirs->id], 'action' => 'done'])->assertOk();

    expect(array_column($response->json('data'), 'id'))->toBe([$mine->id])
        ->and($response->json('failed'))->toHaveKey($theirs->id)
        ->and($mine->fresh()->status)->toBe(ThreadStatus::Done)
        ->and($theirs->fresh()->status)->toBe(ThreadStatus::Open);
});

it('ignores conversations of another workspace and refuses a request it cannot read', function () {
    [, $otherTeam] = $this->workspace();
    $this->withInbox($otherTeam);
    $foreign = InboxThread::factory()->on($this->facebookPage($otherTeam, ['external_id' => '999']))->create();
    $own = ($this->thread)();

    $this->postJson($this->base.'/threads/bulk', ['ids' => [$foreign->id, $own->id], 'action' => 'done'])->assertOk()->assertJsonCount(1, 'data');

    expect($foreign->fresh()->status)->toBe(ThreadStatus::Open);

    $this->postJson($this->base.'/threads/bulk', ['ids' => [$own->id], 'action' => 'delete'])->assertStatus(422);
    $this->postJson($this->base.'/threads/bulk', ['ids' => [], 'action' => 'done'])->assertStatus(422);
    $this->postJson($this->base.'/threads/bulk', ['ids' => ['nope'], 'action' => 'done'])->assertStatus(422);
    $this->postJson($this->base.'/threads/bulk', ['ids' => [$own->id], 'action' => 'assign'])->assertStatus(422);

    $this->withInbox($this->team, false);
    app()->forgetScopedInstances();

    $this->postJson($this->base.'/threads/bulk', ['ids' => [$own->id], 'action' => 'open'])->assertStatus(402);
});

/*
| The badge on the navigation rail
*/
it('shares the number of open unread conversations with every page', function () {
    ($this->thread)();
    ($this->thread)();
    ($this->thread)(['unread_count' => 0]);
    ($this->thread)(['status' => ThreadStatus::Done, 'unread_count' => 2]);
    ($this->thread)(['snoozed_until' => now()->addHour()]);

    $this->withoutVite()->get('/app/plan')->assertOk()->assertInertia(fn (Assert $page) => $page->where('inboxUnread', 2));
});

it('shares no badge when the plan has no inbox or the role cannot see it', function () {
    ($this->thread)();

    $this->withInbox($this->team, false);
    app()->forgetScopedInstances();

    $this->withoutVite()->get('/app/plan')->assertOk()->assertInertia(fn (Assert $page) => $page->where('inboxUnread', null));
    $this->withoutVite()->get($this->base)->assertOk()->assertInertia(fn (Assert $page) => $page
        ->where('locked', true)
        ->where('upgradeUrl', fn (string $url) => str_contains($url, "/settings/workspaces/{$this->team->slug}/billing")));
});

/*
| Attachments
*/
it('tells the screen what came in with a message', function () {
    $thread = ($this->thread)();

    InboxMessage::factory()->in($thread)->create(['external_id' => 'm_1', 'body' => '', 'attachments' => [
        ['type' => 'photo', 'url' => 'https://cdn.example/a/one.jpg'],
        ['type' => 'gifv', 'url' => 'https://cdn.example/a/clip.mp4', 'preview_url' => 'https://cdn.example/a/clip.jpg'],
        ['type' => 'audio/ogg', 'url' => 'https://cdn.example/a/voice.ogg'],
        ['type' => 'file', 'url' => 'https://cdn.example/a/price%20list.pdf'],
        ['type' => 'unknown', 'url' => 'https://cdn.example/a/shot.PNG?sig=1'],
        ['type' => 'image', 'url' => 'javascript:alert(1)'],
        'not an attachment',
    ]]);

    $messages = $this->getJson("{$this->base}/threads/{$thread->id}")->assertOk()->json('messages');

    expect($messages[0]['attachments'])->toBe([
        ['type' => 'image', 'url' => 'https://cdn.example/a/one.jpg', 'name' => 'one.jpg', 'preview_url' => null],
        ['type' => 'video', 'url' => 'https://cdn.example/a/clip.mp4', 'name' => 'clip.mp4', 'preview_url' => 'https://cdn.example/a/clip.jpg'],
        ['type' => 'audio', 'url' => 'https://cdn.example/a/voice.ogg', 'name' => 'voice.ogg', 'preview_url' => null],
        ['type' => 'file', 'url' => 'https://cdn.example/a/price%20list.pdf', 'name' => 'price list.pdf', 'preview_url' => null],
        ['type' => 'image', 'url' => 'https://cdn.example/a/shot.PNG?sig=1', 'name' => 'shot.PNG', 'preview_url' => null],
    ])
        ->and(InboxPresenter::attachments(null))->toBe([]);
});

it('previews a message that is only an attachment', function () {
    app(IngestInboxItems::class)->handle($this->page, [
        new InboxItem(InboxKind::DirectMessage, 'm_1', CarbonImmutable::now(), '', new InboxAuthor('7001', 'Ravi'), threadExternalId: '7001', attachments: [['type' => 'image', 'url' => 'https://cdn.example/a.jpg']]),
    ]);

    $thread = InboxThread::query()->sole();

    expect($thread->last_message_preview)->toBe('Sent an attachment')
        ->and($thread->messages()->sole()->attachments)->toBe([['type' => 'image', 'url' => 'https://cdn.example/a.jpg']]);
});
