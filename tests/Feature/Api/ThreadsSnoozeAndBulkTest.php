<?php

use App\Api\ApiScope;
use App\Api\PublicId;
use App\Enums\TeamRole;
use App\Inbox\ThreadStatus;
use App\Models\InboxMessage;
use App\Models\InboxThread;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Http;
use Tests\Feature\Api\Support\UsesApi;
use Tests\Feature\Inbox\Support\UsesInbox;
use Tests\Feature\Posts\Support\RealChannels;

uses(UsesApi::class, RealChannels::class, UsesInbox::class);

/*
| Snoozing conversations and changing many at once through the public API
| (docs/API.md 4.10).
*/

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2026-11-18 02:00:00', 'UTC'));
    Http::preventStrayRequests();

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

it('snoozes a conversation until a time, lists it under snoozed and brings it back', function () {
    $thread = ($this->thread)();
    $other = ($this->thread)([], 'Still here');
    $path = 'threads/'.($this->thrId)($thread);

    $this->api($this->key, 'GET', $path)->assertOk()->assertJsonPath('snoozed_until', null);

    // A time with an offset; the answer is in UTC.
    $this->api($this->key, 'PATCH', $path, ['snoozed_until' => '2026-11-19T09:00:00+08:00'])
        ->assertOk()
        ->assertJsonPath('status', 'open')
        ->assertJsonPath('snoozed_until', '2026-11-19T01:00:00Z')
        ->assertJsonPath('unread', false);

    expect($thread->fresh()->snoozed_by)->toBe($this->user->id);

    // Out of the open list, in the snoozed one.
    expect($this->api($this->key, 'GET', 'threads')->assertOk()->json('data.*.id'))->toBe([($this->thrId)($other)])
        ->and($this->api($this->key, 'GET', 'threads?status=snoozed')->assertOk()->json('data.*.id'))->toBe([($this->thrId)($thread)])
        ->and($this->api($this->key, 'GET', 'threads?status=snoozed')->json('data.0.snoozed_until'))->toBe('2026-11-19T01:00:00Z');

    // null ends it now.
    $this->api($this->key, 'PATCH', $path, ['snoozed_until' => null])->assertOk()->assertJsonPath('snoozed_until', null);
    expect($this->api($this->key, 'GET', 'threads')->json('data'))->toHaveCount(2)
        ->and($this->api($this->key, 'GET', 'threads?status=snoozed')->json('data'))->toBe([]);

    // The clock ends it too: it is back in the open list, and no longer snoozed.
    $this->api($this->key, 'PATCH', $path, ['snoozed_until' => '2026-11-18T03:00:00Z'])->assertOk();
    $this->travel(2)->hours();

    $this->api($this->key, 'GET', $path)->assertOk()->assertJsonPath('snoozed_until', null)->assertJsonPath('unread', true);
    expect($this->api($this->key, 'GET', 'threads')->json('data'))->toHaveCount(2);

    // Marking it done ends a snooze as well.
    $this->api($this->key, 'PATCH', $path, ['snoozed_until' => '2026-11-20T03:00:00Z'])->assertOk();
    $this->api($this->key, 'PATCH', $path, ['status' => 'done'])->assertOk()->assertJsonPath('status', 'done')->assertJsonPath('snoozed_until', null);
});

it('refuses a snooze without a zone, in the past, too far ahead, or of a conversation that is done', function () {
    $thread = ($this->thread)();
    $path = 'threads/'.($this->thrId)($thread);

    $this->api($this->key, 'PATCH', $path, ['snoozed_until' => '2026-11-19 09:00:00'])
        ->assertUnprocessable()->assertJsonPath('errors.0.field', 'snoozed_until')->assertJsonPath('errors.0.code', 'invalid_timestamp');
    $this->api($this->key, 'PATCH', $path, ['snoozed_until' => '2026-11-17T09:00:00Z'])
        ->assertUnprocessable()->assertJsonPath('errors.0.field', 'snoozed_until');
    $this->api($this->key, 'PATCH', $path, ['snoozed_until' => '2028-01-01T00:00:00Z'])
        ->assertUnprocessable()->assertJsonPath('errors.0.field', 'snoozed_until');
    $this->api($this->key, 'PATCH', $path, ['status' => 'snoozed'])->assertUnprocessable()->assertJsonPath('errors.0.field', 'status');

    $done = ($this->thread)(['status' => 'done', 'unread_count' => 0]);
    $this->api($this->key, 'PATCH', 'threads/'.($this->thrId)($done), ['snoozed_until' => '2026-11-19T09:00:00Z'])
        ->assertConflict()->assertJsonPath('code', 'invalid_state');

    // A test key reads the inbox and never snoozes; a role that only works its own conversations snoozes its own.
    $this->api($this->test, 'PATCH', $path, ['snoozed_until' => '2026-11-19T09:00:00Z'])->assertForbidden()->assertJsonPath('code', 'live_key_required');

    $contributor = $this->member($this->team, TeamRole::Contributor);
    $this->api($this->apiKey($contributor, $this->team), 'PATCH', $path, ['snoozed_until' => '2026-11-19T09:00:00Z'])
        ->assertForbidden()->assertJsonPath('code', 'role_forbidden');

    expect($thread->fresh()->snoozed_until)->toBeNull()
        ->and($done->fresh()->snoozed_until)->toBeNull();
});

it('changes many conversations at once and says which could not be changed', function () {
    $one = ($this->thread)([], 'One');
    $two = ($this->thread)([], 'Two');
    $finished = ($this->thread)(['status' => 'done', 'unread_count' => 0], 'Finished');
    [, $otherTeam] = $this->workspace();
    $this->withInbox($otherTeam);
    $foreign = InboxThread::factory()->on($this->facebookPage($otherTeam, ['external_id' => '222']))->create();

    $ids = fn (InboxThread ...$threads) => array_map($this->thrId, $threads);

    // Done.
    $this->api($this->key, 'POST', 'threads/bulk', ['thread_ids' => $ids($one, $two), 'action' => 'done'])
        ->assertOk()
        ->assertJsonPath('updated', $ids($one, $two))
        ->assertJsonPath('failed', []);

    expect($one->fresh()->status)->toBe(ThreadStatus::Done)->and($two->fresh()->status)->toBe(ThreadStatus::Done);

    // Open again, with one that is somebody else's and one that is not a thread ID.
    $response = $this->api($this->key, 'POST', 'threads/bulk', ['thread_ids' => [...$ids($one, $foreign), 'post_123'], 'action' => 'open'])->assertOk();

    expect($response->json('updated'))->toBe($ids($one))
        ->and(collect($response->json('failed'))->pluck('id')->all())->toEqualCanonicalizing([($this->thrId)($foreign), 'post_123'])
        ->and($response->json('failed.0.detail'))->toBe('No thread with this ID exists in this workspace.')
        ->and($foreign->fresh()->status)->toBe(ThreadStatus::Open);

    // Assign to a member, then to nobody.
    $editor = $this->member($this->team, TeamRole::Editor);

    $this->api($this->key, 'POST', 'threads/bulk', ['thread_ids' => $ids($one, $two), 'action' => 'assign', 'assignee_member_id' => ($this->memId)($editor->id)])
        ->assertOk()->assertJsonCount(2, 'updated');
    expect($one->fresh()->assignee_id)->toBe($editor->id)->and($two->fresh()->assignee_id)->toBe($editor->id);

    $this->api($this->key, 'POST', 'threads/bulk', ['thread_ids' => $ids($one), 'action' => 'assign', 'assignee_member_id' => null])->assertOk();
    expect($one->fresh()->assignee_id)->toBeNull();

    // Snooze: the one that is done is reported, the open one is snoozed.
    $response = $this->api($this->key, 'POST', 'threads/bulk', ['thread_ids' => $ids($one, $finished), 'action' => 'snooze', 'snoozed_until' => '2026-11-19T01:00:00Z'])->assertOk();

    expect($response->json('updated'))->toBe($ids($one))
        ->and($response->json('failed.0.id'))->toBe(($this->thrId)($finished))
        ->and($response->json('failed.0.detail'))->toContain('cannot be snoozed')
        ->and($one->fresh()->isSnoozed())->toBeTrue();

    // Read.
    $unread = ($this->thread)(['unread_count' => 3], 'Unread');
    $this->api($this->key, 'POST', 'threads/bulk', ['thread_ids' => $ids($unread), 'action' => 'read'])->assertOk()->assertJsonPath('updated', $ids($unread));
    expect($unread->fresh()->unread_count)->toBe(0);
});

it('applies the rules of a single change to every conversation of a bulk change', function () {
    $mine = ($this->thread)([], 'Mine');
    $theirs = ($this->thread)(['assignee_id' => $this->user->id], 'Theirs');

    // A contributor works on their own conversations only.
    $contributor = $this->member($this->team, TeamRole::Contributor);
    $mine->forceFill(['assignee_id' => $contributor->id])->save();

    $response = $this->api($this->apiKey($contributor, $this->team), 'POST', 'threads/bulk', [
        'thread_ids' => [($this->thrId)($mine), ($this->thrId)($theirs)],
        'action' => 'done',
    ])->assertOk();

    expect($response->json('updated'))->toBe([($this->thrId)($mine)])
        ->and($response->json('failed.0.id'))->toBe(($this->thrId)($theirs))
        ->and($theirs->fresh()->status)->toBe(ThreadStatus::Open);
});

it('checks the shape of a bulk change, the scope, the key\'s mode, the role and the plan', function () {
    $thread = ($this->thread)();
    $ids = [($this->thrId)($thread)];
    $body = ['thread_ids' => $ids, 'action' => 'done'];

    $this->api($this->key, 'POST', 'threads/bulk', ['thread_ids' => [], 'action' => 'done'])->assertUnprocessable()->assertJsonPath('errors.0.field', 'thread_ids');
    $this->api($this->key, 'POST', 'threads/bulk', ['thread_ids' => array_fill(0, 101, 'thr_x'), 'action' => 'done'])->assertUnprocessable();
    $this->api($this->key, 'POST', 'threads/bulk', ['thread_ids' => $ids, 'action' => 'archive'])->assertUnprocessable()->assertJsonPath('errors.0.field', 'action');
    $this->api($this->key, 'POST', 'threads/bulk', ['thread_ids' => $ids, 'action' => 'assign'])->assertUnprocessable()->assertJsonPath('errors.0.field', 'assignee_member_id');
    $this->api($this->key, 'POST', 'threads/bulk', ['thread_ids' => $ids, 'action' => 'snooze'])->assertUnprocessable()->assertJsonPath('errors.0.field', 'snoozed_until');
    $this->api($this->key, 'POST', 'threads/bulk', ['thread_ids' => $ids, 'action' => 'done', 'snoozed_until' => '2026-11-19T01:00:00Z'])->assertUnprocessable()->assertJsonPath('errors.0.field', 'snoozed_until');
    $this->api($this->key, 'POST', 'threads/bulk', ['thread_ids' => $ids, 'action' => 'snooze', 'snoozed_until' => 'tomorrow'])->assertUnprocessable()->assertJsonPath('errors.0.code', 'invalid_timestamp');
    $this->api($this->key, 'POST', 'threads/bulk', ['thread_ids' => $ids, 'action' => 'assign', 'assignee_member_id' => 'ch_123'])->assertUnprocessable()->assertJsonPath('errors.0.code', 'unknown_reference');
    $this->api($this->key, 'POST', 'threads/bulk', [...$body, 'status' => 'done'])->assertUnprocessable()->assertJsonPath('errors.0.code', 'unknown_field');

    $this->api($this->test, 'POST', 'threads/bulk', $body)->assertForbidden()->assertJsonPath('code', 'live_key_required');
    $this->api($this->apiKey($this->user, $this->team, [ApiScope::InboxRead]), 'POST', 'threads/bulk', $body)
        ->assertForbidden()->assertJsonPath('code', 'insufficient_scope')->assertJsonPath('required_scope', 'inbox:write');
    $this->api($this->apiKey($this->member($this->team, TeamRole::Viewer), $this->team), 'POST', 'threads/bulk', $body)
        ->assertForbidden()->assertJsonPath('code', 'role_forbidden');

    $this->withInbox($this->team, false);
    $this->allowApi($this->team->refresh());
    $this->api($this->key, 'POST', 'threads/bulk', $body)
        ->assertStatus(402)->assertJsonPath('code', 'feature_not_in_plan')->assertJsonPath('upgrade_url', url("/settings/workspaces/{$this->team->slug}/billing").'#plans');

    expect($thread->fresh()->status)->toBe(ThreadStatus::Open);
});
