<?php

use App\Connectors\Inbox\InboxKind;
use App\Flows\Contracts\InboxGateway;
use App\Flows\Steps\StepFailed;
use App\Inbox\FlowsGateway;
use App\Models\InboxMessage;
use App\Models\InboxThread;
use Illuminate\Support\Facades\Http;
use Tests\Feature\Channels\ConnectsChannels;
use Tests\Feature\Inbox\Support\UsesInbox;
use Tests\Feature\Posts\Support\RealChannels;

uses(ConnectsChannels::class, RealChannels::class, UsesInbox::class);

/*
| The Inbox's side of App\Flows\Contracts\InboxGateway. It is not bound in
| the container yet (Flows still binds its stand-in); these tests use it
| directly.
*/

beforeEach(function () {
    $this->freezeSecond();
    [$this->user, $this->team] = $this->workspace();
    $this->withInbox($this->team);
    Http::preventStrayRequests();

    $this->page = $this->facebookPage($this->team);
    $this->gateway = app(FlowsGateway::class);
});

it('is what Flows reaches the Inbox through', function () {
    expect($this->gateway)->toBeInstanceOf(InboxGateway::class)
        ->and($this->gateway->available())->toBeTrue()
        ->and(app(InboxGateway::class))->toBeInstanceOf(FlowsGateway::class);
});

it('hands Flows the message behind MessageReceived, inside its workspace only', function () {
    $thread = InboxThread::factory()->on($this->page)->create(['external_post_url' => 'https://www.facebook.com/111/posts/900']);
    $message = InboxMessage::factory()->in($thread)->create(['body' => 'What is the PRICE?', 'author' => ['id' => '555', 'name' => 'Siti Nur']]);
    [, $other] = $this->workspace();

    $data = $this->gateway->message($this->team->id, $thread->id, $message->id);

    expect($data->kind())->toBe('comment')
        ->and($data->text())->toBe('What is the PRICE?')
        ->and($data->authorId())->toBe('555')
        ->and($data->authorName())->toBe('Siti Nur')
        ->and($data->channelId())->toBe($this->page->id)
        ->and($data->fromSelf())->toBeFalse()
        ->and($data->sentByFlow())->toBeFalse()
        ->and($data->postUrl())->toBe('https://www.facebook.com/111/posts/900')
        ->and($this->gateway->message($other->id, $thread->id, $message->id))->toBeNull()
        ->and($this->gateway->message($this->team->id, $thread->id, '00000000-0000-0000-0000-000000000000'))->toBeNull();
});

it('replies to a comment as the flow, without reading the conversation for the team', function () {
    $thread = InboxThread::factory()->on($this->page)->create(['unread_count' => 1]);
    $message = InboxMessage::factory()->in($thread)->create(['external_id' => $thread->external_thread_id]);

    Http::fake(["graph.facebook.com/v27.0/{$thread->external_thread_id}/comments" => Http::response(['id' => '900_9'])]);

    $id = $this->gateway->replyToComment($this->team->id, $thread->id, $message->id, 'We sent you the price list.', 'flow-1');

    $reply = InboxMessage::query()->findOrFail($id);

    expect($reply->sent_via)->toBe('flow')
        ->and($reply->sent_by)->toBeNull()
        ->and($reply->platform_meta['flow_id'])->toBe('flow-1')
        ->and($reply->delivery_status)->toBe(InboxMessage::SENT)
        ->and($reply->external_id)->toBe('900_9')
        ->and($thread->refresh()->unread_count)->toBe(1)
        ->and($this->gateway->message($this->team->id, $thread->id, $id)->sentByFlow())->toBeTrue();
});

it('says in a sentence what it cannot do', function () {
    $comment = InboxThread::factory()->on($this->page)->create();
    $onComment = InboxMessage::factory()->in($comment)->create();
    $closed = InboxThread::factory()->on($this->page)->kind(InboxKind::DirectMessage)->create(['reply_window_ends_at' => now()->subHour()]);
    $onClosed = InboxMessage::factory()->in($closed)->create();

    expect(fn () => $this->gateway->sendDirectMessage($this->team->id, $comment->id, $onComment->id, 'Hi', 'flow-1'))
        ->toThrow(fn (StepFailed $e) => expect($e->reason)->toBe('not_supported'))
        ->and(fn () => $this->gateway->replyToComment($this->team->id, $closed->id, $onClosed->id, 'Hi', 'flow-1'))
        ->toThrow(fn (StepFailed $e) => expect($e->reason)->toBe('not_a_comment'))
        ->and(fn () => $this->gateway->sendDirectMessage($this->team->id, $closed->id, $onClosed->id, 'Hi', 'flow-1'))
        ->toThrow(fn (StepFailed $e) => expect($e->reason)->toBe('reply_window_closed'))
        ->and(fn () => $this->gateway->replyToComment($this->team->id, $comment->id, '00000000-0000-0000-0000-000000000000', 'Hi', 'flow-1'))
        ->toThrow(fn (StepFailed $e) => expect($e->reason)->toBe('message_gone'));

    Http::assertNothingSent();
});
