<?php

use App\Actions\Flows\EnableFlow;
use App\Actions\Flows\PollSource;
use App\Connectors\Runtime\ConnectorException;
use App\Connectors\Runtime\ErrorKind;
use App\Entitlements\Limit;
use App\Enums\PostStatus;
use App\Enums\PostTargetStatus;
use App\Enums\TeamRole;
use App\Events\Posts\PostTargetPublished;
use App\Flows\FlowEngine;
use App\Flows\FlowRunner;
use App\Flows\FlowStatus;
use App\Flows\Inbox\MessageData;
use App\Flows\RunStatus;
use App\Flows\Steps\SendWebhookStep;
use App\Flows\Steps\StepFailed;
use App\Flows\Template;
use App\Flows\TriggerContext;
use App\Flows\TriggerType;
use App\Jobs\RunFlowJob;
use App\Models\Flow;
use App\Models\FlowRun;
use App\Models\Post;
use App\Models\PostTarget;
use App\Notifications\Flows\FlowMessageNotification;
use App\Notifications\Flows\FlowPausedNotification;
use App\Providers\FlowsServiceProvider;
use App\Webhooks\WebhookSignature;
use Carbon\CarbonImmutable;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Tests\Feature\Flows\Support\BuildsFlows;

uses(BuildsFlows::class);

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2026-11-18 02:00:00', 'UTC'));
    Http::preventStrayRequests();
    $this->fakeDns();

    [$this->user, $this->team] = $this->workspace();
    $this->commentingPlatform();
    $this->fakeMedia();
    $this->channel = $this->fakeChannel($this->team, ['name' => 'Ada on X']);
});

/** Publish a post on the test channel through the real engine. */
function publish($test, string $text = 'Hello world'): PostTarget
{
    $post = $test->scheduled($test->user, $test->team, [$test->channel], '+1 hour', $text);
    $test->makeDue($post);
    $test->tick();

    return $test->target($post)->refresh();
}

/** A new item arrives in the feed and the feed is checked. */
function newItem($test, $source, array $item): void
{
    $test->travel(20)->minutes();
    $test->serveFeed([$item]);
    app(PollSource::class)->handle($source->fresh());
}

function comment($test, string $text, string $id = 'm-1', string $author = 'fan-1', array $extra = []): MessageData
{
    return new MessageData(...[
        'teamId' => $test->team->id,
        'threadId' => 't-1',
        'messageId' => $id,
        'kind' => 'comment',
        'channelId' => $test->channel->id,
        'text' => $text,
        'authorId' => $author,
        'authorName' => 'Sam',
        ...$extra,
    ]);
}

// --- Templates --------------------------------------------------------------

it('fills variables into a template and leaves everything else alone', function () {
    $text = Template::render("{{ item.title }}\n\n\n\n{{item.link}} {{item.author}}  by {{unknown.thing}} {literal}", [
        'item.title' => 'Hello',
        'item.link' => 'https://acme.io/a',
        'item.author' => '',
    ]);

    expect($text)->toBe("Hello\n\nhttps://acme.io/a by {{unknown.thing}} {literal}");
});

// --- Feed item -> post ------------------------------------------------------

it('turns a new feed item into a queued post that counts against the monthly allowance', function () {
    $this->dailySlots($this->channel);
    $source = $this->source($this->user, $this->team);

    $flow = $this->flow($this->user, $this->team, ['type' => 'source_item_found', 'config' => ['source_id' => $source->id]], [[
        'type' => 'create_post',
        'config' => ['mode' => 'queue', 'channel_ids' => [$this->channel->id], 'text_template' => "{{item.title}}\n{{item.link}}"],
    ]]);

    newItem($this, $source, ['guid' => 'n-1', 'title' => 'Fresh news']);

    $run = $this->onlyRun($flow);
    $post = Post::query()->where('team_id', $this->team->id)->sole();

    expect($run->status)->toBe(RunStatus::Succeeded)
        ->and($run->steps[0]['status'])->toBe('succeeded')
        ->and($run->steps[0]['output']['post_id'])->toBe($post->id)
        ->and($post->origin)->toBe('flow')
        ->and($post->author_id)->toBe($this->user->id)
        ->and($post->body)->toBe("Fresh news\nhttps://blog.acme.io/n-1")
        ->and($post->status)->toBe(PostStatus::Scheduled)
        ->and($post->schedule_mode)->toBe('queue')
        ->and($post->metadata['flow'])->toMatchArray(['id' => $flow->id, 'run_id' => $run->id, 'chain' => [$flow->id]])
        ->and($this->target($post)->slot_at)->not->toBeNull()
        ->and($this->postsUsed($this->team))->toBe(1)
        ->and($flow->fresh()->run_count)->toBe(1)
        ->and($flow->fresh()->last_run_status)->toBe('succeeded');
});

it('schedules the post some minutes later when asked to', function () {
    $this->freezeSecond();
    $source = $this->source($this->user, $this->team);

    $flow = $this->flow($this->user, $this->team, ['type' => 'source_item_found', 'config' => ['source_id' => $source->id]], [[
        'type' => 'create_post',
        'config' => ['mode' => 'offset', 'offset_minutes' => 90, 'channel_ids' => [$this->channel->id], 'text_template' => '{{item.title}}'],
    ]]);

    newItem($this, $source, ['guid' => 'n-1', 'title' => 'Later']);

    $post = Post::query()->where('team_id', $this->team->id)->sole();

    expect($this->onlyRun($flow)->status)->toBe(RunStatus::Succeeded)
        ->and($post->status)->toBe(PostStatus::Scheduled)
        ->and($post->scheduled_at->toIso8601String())->toBe(now()->addMinutes(90)->toIso8601String());
});

it('still makes the post when the image of the item cannot be fetched', function () {
    $source = $this->source($this->user, $this->team);

    $flow = $this->flow($this->user, $this->team, ['type' => 'source_item_found', 'config' => ['source_id' => $source->id]], [[
        'type' => 'create_post',
        'config' => ['mode' => 'draft', 'channel_ids' => [$this->channel->id], 'text_template' => '{{item.title}}', 'include_image' => true],
    ]]);

    Http::fake(['https://cdn.acme.io/*' => Http::response('Not found', 404)]);
    newItem($this, $source, ['guid' => 'n-1', 'title' => 'With a picture', 'image' => 'https://cdn.acme.io/gone.jpg']);

    $run = $this->onlyRun($flow);

    expect($run->status)->toBe(RunStatus::Succeeded)
        ->and($run->steps[0]['output']['image'])->toContain('made without it')
        ->and(Post::query()->where('team_id', $this->team->id)->sole()->body)->toBe('With a picture');
});

it('keeps the post as a draft and fails the run with the reason when the plan is used up', function () {
    $this->dailySlots($this->channel);
    $this->planFor($this->team, [Limit::PostsMonthly->value => 0, Limit::ActiveFlows->value => 5, Limit::Channels->value => 5]);
    $source = $this->source($this->user, $this->team);

    $flow = $this->flow($this->user, $this->team, ['type' => 'source_item_found', 'config' => ['source_id' => $source->id]], [
        ['type' => 'create_post', 'config' => ['mode' => 'queue', 'channel_ids' => [$this->channel->id], 'text_template' => '{{item.title}}']],
        ['type' => 'notify', 'config' => ['audience' => 'creator', 'channels' => ['in_app'], 'message' => 'Posted {{item.title}}']],
    ]);

    Notification::fake();
    newItem($this, $source, ['guid' => 'n-1', 'title' => 'Over the limit']);

    $run = $this->onlyRun($flow);
    $post = Post::query()->where('team_id', $this->team->id)->sole();

    expect($run->status)->toBe(RunStatus::Failed)
        ->and($run->error)->toContain('posts per month')->toContain('kept as a draft')
        ->and($run->steps[0]['status'])->toBe('failed')
        ->and($run->steps[0]['error']['code'])->toBe('plan_limit')
        ->and($run->steps[0]['output']['post_id'])->toBe($post->id)
        // An action that fails stops the run: the next one never starts.
        ->and($run->steps[1]['status'])->toBe('pending')
        ->and($post->status)->toBe(PostStatus::Draft)
        ->and($post->origin)->toBe('flow')
        ->and($flow->fresh()->consecutive_failures)->toBe(1);

    Notification::assertNothingSent();
});

it('checks conditions and records a skipped run with the reason', function () {
    $source = $this->source($this->user, $this->team);

    $flow = $this->flow($this->user, $this->team, ['type' => 'source_item_found', 'config' => ['source_id' => $source->id]], [[
        'type' => 'create_post',
        'config' => ['mode' => 'draft', 'channel_ids' => [$this->channel->id], 'text_template' => '{{item.title}}'],
    ]], [
        ['type' => 'item_field', 'field' => 'title', 'operator' => 'contains', 'value' => 'recipe'],
        ['type' => 'text', 'operator' => 'not_contains', 'value' => 'sponsored'],
        ['type' => 'has_image', 'operator' => 'is', 'value' => true],
    ]);

    $this->travel(20)->minutes();
    $this->serveFeed([
        ['guid' => 'a', 'title' => 'A Recipe for bread', 'image' => 'https://cdn.acme.io/a.jpg'],
        ['guid' => 'b', 'title' => 'Company news', 'image' => 'https://cdn.acme.io/b.jpg'],
        ['guid' => 'c', 'title' => 'Recipe (sponsored)', 'image' => 'https://cdn.acme.io/c.jpg'],
        ['guid' => 'd', 'title' => 'Recipe without picture'],
    ]);
    app(PollSource::class)->handle($source->fresh());

    $runs = collect($this->runs($flow))->keyBy(fn (FlowRun $run) => $run->context['variables']['item.title']);

    expect($runs)->toHaveCount(4)
        ->and($runs['A Recipe for bread']->status)->toBe(RunStatus::Succeeded)
        ->and($runs['Company news']->status)->toBe(RunStatus::Skipped)
        ->and($runs['Company news']->error)->toContain('title contains "recipe"')
        ->and($runs['Recipe (sponsored)']->error)->toContain('not contains "sponsored"')
        ->and($runs['Recipe without picture']->error)->toContain('item has an image')
        ->and(Post::query()->where('team_id', $this->team->id)->count())->toBe(1)
        // A skipped run is not a failure.
        ->and($flow->fresh()->consecutive_failures)->toBe(0);
});

it('only runs inside the chosen days and hours, in the workspace timezone', function () {
    $this->team->forceFill(['timezone' => 'Asia/Kuala_Lumpur'])->save();

    // 2026-11-18 02:00 UTC is Wednesday 10:00 in Kuala Lumpur.
    $flow = $this->flow($this->user, $this->team, ['type' => 'post_published', 'config' => []], [
        ['type' => 'notify', 'config' => ['audience' => 'creator', 'channels' => ['in_app'], 'message' => 'Out']],
    ], [['type' => 'time', 'operator' => 'within', 'value' => ['days' => [1, 2, 3, 4, 5], 'from' => '09:00', 'to' => '17:00']]]);

    Notification::fake();
    publish($this);

    $this->travelTo(CarbonImmutable::parse('2026-11-18 12:00:00', 'UTC'));
    publish($this, 'An evening post');

    $runs = $this->runs($flow);

    expect($runs)->toHaveCount(2)
        ->and($runs[0]->status)->toBe(RunStatus::Succeeded)
        ->and($runs[1]->status)->toBe(RunStatus::Skipped)
        ->and($runs[1]->error)->toContain('time is within the chosen hours');
});

// --- Post published ---------------------------------------------------------

it('adds a first comment after a post is published, once per channel', function () {
    $other = $this->fakeChannel($this->team, ['name' => 'Second']);

    $flow = $this->flow($this->user, $this->team, ['type' => 'post_published', 'config' => ['channel_ids' => [$this->channel->id]]], [
        ['type' => 'add_first_comment', 'config' => ['text' => 'More at acme.io · posted on {{channel.name}}']],
    ]);

    $post = $this->scheduled($this->user, $this->team, [$this->channel, $other]);
    $this->makeDue($post);
    $this->tick();

    $target = $this->target($post, $this->channel);
    $run = $this->onlyRun($flow);

    expect($this->platform->comments)->toBe([['post' => $target->external_id, 'text' => 'More at acme.io · posted on Ada on X']])
        ->and($run->status)->toBe(RunStatus::Succeeded)
        ->and($run->trigger_key)->toBe("target_published:{$target->id}")
        ->and($run->steps[0]['output'])->toMatchArray(['comment_id' => 'comment-1', 'post_id' => $post->id]);
});

it('fails the run with what the platform said when the comment is refused', function () {
    $flow = $this->flow($this->user, $this->team, ['type' => 'post_published', 'config' => []], [
        ['type' => 'add_first_comment', 'config' => ['text' => 'First!']],
    ]);

    $this->platform->commentError = new ConnectorException(ErrorKind::Permanent, 'X refused the comment: duplicate content.');
    publish($this);

    $run = $this->onlyRun($flow);

    expect($run->status)->toBe(RunStatus::Failed)
        ->and($run->steps[0]['error'])->toBe(['code' => 'platform_error', 'message' => 'X refused the comment: duplicate content.']);
});

it('says so when the platform cannot take a first comment', function () {
    // The plain scripted platform cannot comment.
    $this->fakePlatform();

    $flow = $this->flow($this->user, $this->team, ['type' => 'post_published', 'config' => []], [
        ['type' => 'add_first_comment', 'config' => ['text' => 'First!']],
    ]);

    publish($this);

    expect($this->onlyRun($flow)->steps[0]['error']['code'])->toBe('not_supported');
});

it('posts a copy after some hours through the scheduled command, and the copy does not set the flow off again', function () {
    $flow = $this->flow($this->user, $this->team, ['type' => 'post_published', 'config' => []], [
        ['type' => 'repost_after', 'config' => ['hours' => 24]],
    ]);

    $target = publish($this, 'Evergreen tip');
    $run = $this->onlyRun($flow);

    expect($run->status)->toBe(RunStatus::Waiting)
        ->and($run->resume_at->toIso8601String())->toBe($target->published_at->addHours(24)->toIso8601String())
        ->and($run->steps[0]['status'])->toBe('waiting')
        ->and(Post::query()->where('team_id', $this->team->id)->count())->toBe(1);

    // Too early: nothing happens, however often the clock ticks.
    $this->travel(23)->hours();
    $this->artisan('flows:run')->expectsOutputToContain('Queued 0 run(s)')->assertSuccessful();
    expect(app(FlowRunner::class)->run($run->id))->toBeNull();

    $this->travel(61)->minutes();
    $this->artisan('flows:run')->expectsOutputToContain('Queued 1 run(s)')->assertSuccessful();

    $copy = Post::query()->where('team_id', $this->team->id)->where('id', '!=', $target->post_id)->sole();

    expect($run->fresh()->status)->toBe(RunStatus::Succeeded)
        ->and($copy->origin)->toBe('flow')
        ->and($copy->body)->toBe('Evergreen tip')
        ->and($copy->metadata['flow'])->toMatchArray(['repost_of' => $target->post_id, 'chain' => [$flow->id]])
        ->and($this->target($copy)->channel_id)->toBe($this->channel->id);

    // The copy goes out: the same flow sees its own work and stays out of it.
    $this->tick();

    $runs = $this->runs($flow);

    expect($this->target($copy)->refresh()->status)->toBe(PostTargetStatus::Published)
        ->and($runs)->toHaveCount(2)
        ->and($runs[1]->status)->toBe(RunStatus::Skipped)
        ->and($runs[1]->error)->toContain('Loop protection')
        ->and(Post::query()->where('team_id', $this->team->id)->count())->toBe(2);

    // And running the finished run again does nothing.
    $this->artisan('flows:run')->expectsOutputToContain('Queued 0 run(s)')->assertSuccessful();
    expect(Post::query()->where('team_id', $this->team->id)->count())->toBe(2);
});

it('deletes a published post from the platform after its time, once', function () {
    $flow = $this->flow($this->user, $this->team, ['type' => 'post_published', 'config' => []], [
        ['type' => 'delete_after', 'config' => ['hours' => 48]],
    ]);

    $target = publish($this, 'Flash sale today');
    $run = $this->onlyRun($flow);

    expect($run->status)->toBe(RunStatus::Waiting)->and($this->platform->deleted)->toBe([]);

    $this->travel(49)->hours();
    $this->artisan('flows:run')->assertSuccessful();

    expect($run->fresh()->status)->toBe(RunStatus::Succeeded)
        ->and($this->platform->deleted)->toBe([$target->external_id])
        ->and($target->fresh()->status)->toBe(PostTargetStatus::Removed)
        ->and($target->fresh()->removed_at)->not->toBeNull()
        ->and(auditEntry('post.target.removed'))->not->toBeNull();

    $this->artisan('flows:run')->assertSuccessful();
    expect($this->platform->deleted)->toHaveCount(1);
});

it('deletes on a fixed date, and says so when the platform cannot delete', function () {
    $this->platform->canDelete = false;

    $flow = $this->flow($this->user, $this->team, ['type' => 'post_published', 'config' => []], [
        ['type' => 'delete_after', 'config' => ['at' => '2026-12-01T00:00:00Z']],
    ]);

    publish($this);
    $run = $this->onlyRun($flow);

    expect($run->resume_at->toIso8601String())->toBe('2026-12-01T00:00:00+00:00');

    $this->travelTo(CarbonImmutable::parse('2026-12-01 00:01:00', 'UTC'));
    $this->artisan('flows:run')->assertSuccessful();

    expect($run->fresh()->status)->toBe(RunStatus::Failed)
        ->and($run->fresh()->steps[0]['error']['code'])->toBe('not_supported')
        ->and($this->platform->deleted)->toBe([]);
});

it('waits first when an action says so, and survives the queue losing the job', function () {
    $flow = $this->flow($this->user, $this->team, ['type' => 'post_published', 'config' => []], [
        ['type' => 'add_first_comment', 'delay_minutes' => 10, 'config' => ['text' => 'A little later']],
    ]);

    // The queue swallows every job: only the row knows the run exists.
    Queue::fake([RunFlowJob::class]);
    publish($this);

    $run = $this->onlyRun($flow);
    expect($run->status)->toBe(RunStatus::Pending)->and($this->platform->comments)->toBe([]);

    // The scheduled command finds it a minute later and a worker starts it.
    $this->travel(2)->minutes();
    $this->artisan('flows:run')->expectsOutputToContain('Queued 1 run(s)')->assertSuccessful();
    Queue::assertPushed(RunFlowJob::class, 2);

    app(FlowRunner::class)->run($run->id);
    expect($run->fresh()->status)->toBe(RunStatus::Waiting)
        ->and($run->fresh()->resume_at->toIso8601String())->toBe(now()->addMinutes(10)->toIso8601String());

    $this->travel(11)->minutes();
    app(FlowRunner::class)->run($run->id);

    expect($run->fresh()->status)->toBe(RunStatus::Succeeded)->and($this->platform->comments)->toHaveCount(1);
});

// --- Idempotency ------------------------------------------------------------

it('runs a run once, however many workers pick it up', function () {
    $flow = $this->flow($this->user, $this->team, ['type' => 'post_published', 'config' => []], [
        ['type' => 'add_first_comment', 'config' => ['text' => 'Once']],
    ]);

    publish($this);
    $run = $this->onlyRun($flow);

    expect(app(FlowRunner::class)->run($run->id))->toBeNull();
    (new RunFlowJob($run->id))->handle(app(FlowRunner::class));

    expect($this->platform->comments)->toHaveCount(1)->and($flow->fresh()->run_count)->toBe(1);
});

it('fires once per flow for the same trigger', function () {
    $flow = $this->flow($this->user, $this->team, ['type' => 'post_published', 'config' => []], [
        ['type' => 'add_first_comment', 'config' => ['text' => 'Once']],
    ]);

    $target = publish($this);

    // The platform event arrives a second time.
    event(new PostTargetPublished($target->id, $target->post_id, $this->team->id));

    expect($this->runs($flow))->toHaveCount(1)->and($this->platform->comments)->toHaveCount(1);
});

it('does not repeat an action that speaks on a platform when its worker died half way', function () {
    $flow = $this->flow($this->user, $this->team, ['type' => 'post_published', 'config' => []], [
        ['type' => 'add_first_comment', 'config' => ['text' => 'Maybe sent']],
    ]);

    Queue::fake([RunFlowJob::class]);
    publish($this);
    $run = $this->onlyRun($flow);

    // A worker claimed it, started the comment, and was never heard from again.
    $run->forceFill([
        'status' => RunStatus::Running,
        'lease_expires_at' => now()->subMinute(),
        'steps' => [['type' => 'add_first_comment', 'status' => 'running', 'attempts' => 1]],
    ])->save();

    $this->artisan('flows:run')->expectsOutputToContain('Queued 1 run(s)')->assertSuccessful();
    app(FlowRunner::class)->run($run->id);

    expect($run->fresh()->status)->toBe(RunStatus::Failed)
        ->and($run->fresh()->steps[0]['error']['code'])->toBe('unknown_outcome')
        ->and($this->platform->comments)->toBe([]);
});

it('picks an interrupted post creation up where it stopped instead of writing a second post', function () {
    $this->dailySlots($this->channel);
    $source = $this->source($this->user, $this->team);

    $flow = $this->flow($this->user, $this->team, ['type' => 'source_item_found', 'config' => ['source_id' => $source->id]], [[
        'type' => 'create_post',
        'config' => ['mode' => 'queue', 'channel_ids' => [$this->channel->id], 'text_template' => '{{item.title}}'],
    ]]);

    Queue::fake([RunFlowJob::class]);
    newItem($this, $source, ['guid' => 'n-1', 'title' => 'Half done']);
    $run = $this->onlyRun($flow);

    // The draft was written and noted, then the worker died before queueing it.
    $draft = $this->draft($this->user, $this->team, [$this->channel], 'Half done');
    $run->forceFill([
        'status' => RunStatus::Running,
        'lease_expires_at' => now()->subMinute(),
        'steps' => [['type' => 'create_post', 'status' => 'running', 'attempts' => 1, 'output' => ['post_id' => $draft->id]]],
    ])->save();

    app(FlowRunner::class)->run($run->id);

    expect($run->fresh()->status)->toBe(RunStatus::Succeeded)
        ->and(Post::query()->where('team_id', $this->team->id)->count())->toBe(1)
        ->and($draft->fresh()->status)->toBe(PostStatus::Scheduled);
});

// --- Post failed, notifications, webhooks -----------------------------------

it('notifies the chosen people in the app and by email when a post fails', function () {
    $admin = $this->member($this->team, TeamRole::Admin);
    $this->member($this->team, TeamRole::Viewer);

    $flow = $this->flow($this->user, $this->team, ['type' => 'post_failed', 'config' => []], [
        ['type' => 'notify', 'config' => ['audience' => 'admins', 'channels' => ['in_app', 'email'], 'message' => '{{channel.name}} failed: {{error.message}}']],
    ]);

    Notification::fake();

    $this->platform->on('publish', new ConnectorException(ErrorKind::Permanent, 'X refused the post.'));
    $post = $this->scheduled($this->user, $this->team, [$this->channel]);
    $this->makeDue($post);
    $this->tick();

    expect($this->target($post)->refresh()->status)->toBe(PostTargetStatus::Failed);

    $run = $this->onlyRun($flow);

    expect($run->status)->toBe(RunStatus::Succeeded)->and($run->steps[0]['output'])->toBe(['notified' => 2]);

    Notification::assertSentTo([$this->user, $admin], FlowMessageNotification::class, function (FlowMessageNotification $notification, array $channels) use ($post) {
        return $channels === ['database', 'mail']
            && $notification->message === 'Ada on X failed: X refused the post.'
            && $notification->postId === $post->id;
    });
    // The engine's own notice to the author is not ours to count.
    Notification::assertSentTimes(FlowMessageNotification::class, 2);
});

it('stores the notification and renders its email', function () {
    $flow = $this->flow($this->user, $this->team, ['type' => 'post_published', 'config' => []], [
        ['type' => 'notify', 'config' => ['audience' => 'creator', 'channels' => ['in_app', 'email'], 'message' => 'It is out: {{post.url}}']],
    ]);

    $target = publish($this);
    $stored = $this->user->notifications()->sole();

    expect($stored->data)->toMatchArray([
        'kind' => 'flow_message',
        'flow_id' => $flow->id,
        'message' => "It is out: {$target->external_url}",
        'post_id' => $target->post_id,
    ]);

    $mail = (new FlowMessageNotification($flow->load('team'), 'Hello', ['mail'], 'Published on Ada on X', $target->post_id))->toMail($this->user);

    expect($mail->subject)->toContain('Test flow')->and($mail->actionUrl)->toContain('/app/plan');
});

it('calls a webhook with a signed request through the safe client', function () {
    $this->freezeSecond();
    Http::fake(['https://hooks.acme.io/*' => Http::response('ok', 200)]);

    $flow = $this->flow($this->user, $this->team, ['type' => 'post_published', 'config' => []], [
        ['type' => 'send_webhook', 'config' => ['url' => 'https://hooks.acme.io/zenister']],
    ]);

    $target = publish($this);
    $run = $this->onlyRun($flow);

    expect($run->status)->toBe(RunStatus::Succeeded)->and($run->steps[0]['output']['response_status'])->toBe(200);

    Http::assertSent(function (Request $request) use ($flow, $run, $target) {
        $body = $request->body();
        $data = json_decode($body, true);

        return $request->url() === 'https://hooks.acme.io/zenister'
            && $request->method() === 'POST'
            && $request->hasHeader('User-Agent', SendWebhookStep::USER_AGENT)
            && $request->header('webhook-id')[0] === "{$run->id}.0"
            && WebhookSignature::verify($flow->signing_secret, "{$run->id}.0", now()->getTimestamp(), $body, $request->header('webhook-signature')[0])
            && $data['type'] === 'flow.action'
            && $data['data']['flow'] === ['id' => $flow->id, 'name' => 'Test flow']
            && $data['data']['trigger']['type'] === 'post_published'
            && $data['data']['variables']['post.url'] === $target->external_url
            && $data['data']['refs']['target_id'] === $target->id;
    });
});

it('never calls a webhook address that turns out to be private', function () {
    $flow = $this->flow($this->user, $this->team, ['type' => 'post_published', 'config' => []], [
        ['type' => 'send_webhook', 'config' => ['url' => 'https://hooks.acme.io/zenister']],
    ]);

    // The name pointed somewhere public when the flow was saved. Not any more.
    $this->fakeDns(['hooks.acme.io' => ['169.254.169.254']]);
    publish($this);

    $run = $this->onlyRun($flow);

    expect($run->status)->toBe(RunStatus::Failed)
        ->and($run->steps[0]['error']['code'])->toBe('blocked_address');

    Http::assertNothingSent();
});

it('tries a webhook again a little later when the address is down, then gives up', function () {
    Http::fake(['https://hooks.acme.io/*' => Http::sequence()->push('', 503)->push('', 503)->push('', 503)]);

    $flow = $this->flow($this->user, $this->team, ['type' => 'post_published', 'config' => []], [
        ['type' => 'send_webhook', 'config' => ['url' => 'https://hooks.acme.io/zenister']],
    ]);

    publish($this);
    $run = $this->onlyRun($flow);

    expect($run->status)->toBe(RunStatus::Waiting)
        ->and($run->steps[0]['error']['message'])->toBe('The address answered 503.');

    foreach ([3, 5] as $minutes) {
        $this->travel($minutes)->minutes();
        $this->artisan('flows:run')->assertSuccessful();
    }

    expect($run->fresh()->status)->toBe(RunStatus::Failed)
        ->and($run->fresh()->steps[0]['attempts'])->toBe(3)
        ->and($run->fresh()->error)->toBe('The address answered 503.');

    Http::assertSentCount(3);
});

// --- Safety -----------------------------------------------------------------

it('stops a chain of flows after a few steps', function () {
    config(['flows.max_depth' => 2]);

    $flow = $this->flow($this->user, $this->team, ['type' => 'post_published', 'config' => []], [
        ['type' => 'add_first_comment', 'config' => ['text' => 'Hi']],
    ]);

    $runs = app(FlowEngine::class)->fire($this->team, new TriggerContext(
        TriggerType::PostPublished,
        'target_published:made-up',
        'Published',
        chain: ['11111111-1111-4111-8111-111111111111', '22222222-2222-4222-8222-222222222222'],
    ));

    expect($runs)->toHaveCount(1)
        ->and($runs[0]->status)->toBe(RunStatus::Skipped)
        ->and($runs[0]->error)->toContain('2 flows in a row')
        ->and($runs[0]->depth)->toBe(2)
        ->and($this->platform->comments)->toBe([]);
});

it('lets a second flow act on a post a first flow made, once', function () {
    $this->planFor($this->team, []);
    $this->dailySlots($this->channel);
    $source = $this->source($this->user, $this->team);

    $maker = $this->flow($this->user, $this->team, ['type' => 'source_item_found', 'config' => ['source_id' => $source->id]], [[
        'type' => 'create_post',
        'config' => ['mode' => 'queue', 'channel_ids' => [$this->channel->id], 'text_template' => '{{item.title}}'],
    ]], name: 'Maker');

    $commenter = $this->flow($this->user, $this->team, ['type' => 'post_published', 'config' => []], [
        ['type' => 'add_first_comment', 'config' => ['text' => 'Read more on the blog']],
    ], name: 'Commenter');

    newItem($this, $source, ['guid' => 'n-1', 'title' => 'From the blog']);

    $post = Post::query()->where('team_id', $this->team->id)->sole();
    $this->makeDue($post);
    $this->tick();

    $run = $this->onlyRun($commenter);

    expect($run->status)->toBe(RunStatus::Succeeded)
        ->and($run->depth)->toBe(1)
        ->and($run->context['chain'])->toBe([$maker->id])
        ->and($this->platform->comments)->toHaveCount(1);
});

it('caps how often one flow may run in an hour', function () {
    config(['flows.max_runs_per_hour' => 2]);

    $flow = $this->flow($this->user, $this->team, ['type' => 'post_published', 'config' => []], [
        ['type' => 'add_first_comment', 'config' => ['text' => 'Hi']],
    ]);

    foreach (range(1, 3) as $n) {
        publish($this, "Post {$n}");
    }

    $runs = $this->runs($flow);

    expect(array_map(fn (FlowRun $run) => $run->status, $runs))->toBe([RunStatus::Succeeded, RunStatus::Succeeded, RunStatus::Skipped])
        ->and($runs[2]->error)->toContain('2 times in the last hour')
        ->and($this->platform->comments)->toHaveCount(2);

    // An hour later it runs again.
    $this->travel(61)->minutes();
    publish($this, 'Post 4');

    expect($this->platform->comments)->toHaveCount(3);
});

it('pauses a flow that keeps failing, tells its owner once, and starts clean when switched back on', function () {
    config(['flows.pause_after_failures' => 3]);

    $editor = $this->member($this->team, TeamRole::Editor);

    $flow = $this->flow($editor, $this->team, ['type' => 'post_published', 'config' => []], [
        ['type' => 'add_first_comment', 'config' => ['text' => 'Hi']],
    ]);

    $this->platform->commentError = new ConnectorException(ErrorKind::Permanent, 'X refused the comment.');
    Notification::fake();

    foreach (range(1, 4) as $n) {
        publish($this, "Post {$n}");
    }

    $flow->refresh();

    expect($flow->status)->toBe(FlowStatus::Errored)
        ->and($flow->consecutive_failures)->toBe(3)
        ->and($flow->paused_reason)->toContain('3 runs failed in a row')->toContain('X refused the comment.')
        // The fourth post found the flow paused: no run at all.
        ->and($this->runs($flow))->toHaveCount(3)
        ->and(auditEntry('flow.paused_by_system')?->subject_id)->toBe($flow->id);

    Notification::assertSentTo([$editor, $this->user], FlowPausedNotification::class);
    Notification::assertCount(2);

    $this->platform->commentError = null;
    app(EnableFlow::class)->handle($editor, $flow);

    expect($flow->fresh()->status)->toBe(FlowStatus::Active)
        ->and($flow->fresh()->consecutive_failures)->toBe(0)
        ->and($flow->fresh()->paused_reason)->toBeNull();
});

it('resets the fuse on a success', function () {
    $flow = $this->flow($this->user, $this->team, ['type' => 'post_published', 'config' => []], [
        ['type' => 'add_first_comment', 'config' => ['text' => 'Hi']],
    ]);

    $this->platform->commentError = new ConnectorException(ErrorKind::Permanent, 'No.');
    publish($this, 'One');
    publish($this, 'Two');
    expect($flow->fresh()->consecutive_failures)->toBe(2);

    $this->platform->commentError = null;
    publish($this, 'Three');
    expect($flow->fresh()->consecutive_failures)->toBe(0);
});

it('does not run flows that are switched off, of another workspace, or for a test post', function () {
    [$stranger, $elsewhere] = $this->workspace();

    $off = $this->flow($this->user, $this->team, ['type' => 'post_published', 'config' => []], [['type' => 'add_first_comment', 'config' => ['text' => 'Hi']]], enable: false);
    $other = $this->flow($stranger, $elsewhere, ['type' => 'post_published', 'config' => []], [['type' => 'add_first_comment', 'config' => ['text' => 'Hi']]]);

    publish($this);

    $live = $this->flow($this->user, $this->team, ['type' => 'post_published', 'config' => []], [['type' => 'add_first_comment', 'config' => ['text' => 'Hi']]], name: 'Live');

    $post = $this->scheduled($this->user, $this->team, [$this->channel]);
    $post->forceFill(['livemode' => false])->save();
    $target = $this->target($post);
    event(new PostTargetPublished($target->id, $post->id, $this->team->id));

    expect(FlowRun::query()->count())->toBe(0)->and($this->platform->comments)->toBe([]);
});

it('acts as the workspace owner once the member who made the flow may no longer manage flows', function () {
    $editor = $this->member($this->team, TeamRole::Editor);
    $source = $this->source($this->user, $this->team);

    $flow = $this->flow($editor, $this->team, ['type' => 'source_item_found', 'config' => ['source_id' => $source->id]], [[
        'type' => 'create_post',
        'config' => ['mode' => 'draft', 'channel_ids' => [$this->channel->id], 'text_template' => '{{item.title}}'],
    ]]);

    $this->team->members()->updateExistingPivot($editor->id, ['role' => TeamRole::Viewer->value]);

    newItem($this, $source, ['guid' => 'n-1', 'title' => 'Still runs']);

    expect($this->onlyRun($flow)->status)->toBe(RunStatus::Succeeded)
        ->and(Post::query()->where('team_id', $this->team->id)->sole()->author_id)->toBe($this->user->id);
});

// --- Inbox: keyword -> reply ------------------------------------------------

it('replies to a comment with a keyword and sends a direct message, through the Inbox', function () {
    $inbox = $this->fakeInbox();

    $flow = $this->flow($this->user, $this->team, ['type' => 'message_keyword_matched', 'config' => ['keywords' => ['price', 'how much'], 'kinds' => ['comment']]], [
        ['type' => 'reply_comment', 'config' => ['text' => 'Hi {{message.author}}, check your messages!']],
        ['type' => 'send_dm', 'config' => ['text' => 'It is $20. You wrote: {{message.text}}']],
    ]);

    event(comment($this, 'What is the PRICE of this?'));
    event(comment($this, 'Lovely photo', 'm-2', 'fan-2'));

    $run = $this->onlyRun($flow);

    expect($run->status)->toBe(RunStatus::Succeeded)
        ->and($run->trigger_key)->toBe('message:m-1')
        ->and($inbox->sent)->toBe([
            ['kind' => 'reply', 'thread' => 't-1', 'message' => 'm-1', 'text' => 'Hi Sam, check your messages!', 'flow' => $flow->id],
            ['kind' => 'dm', 'thread' => 't-1', 'message' => 'm-1', 'text' => 'It is $20. You wrote: What is the PRICE of this?', 'flow' => $flow->id],
        ]);
});

it('answers one person once a day per flow, and never its own or another flow\'s words', function () {
    $inbox = $this->fakeInbox();

    $flow = $this->flow($this->user, $this->team, ['type' => 'message_keyword_matched', 'config' => ['keywords' => ['price'], 'kinds' => ['comment', 'dm']]], [
        ['type' => 'reply_comment', 'config' => ['text' => 'See our price list.']],
    ]);

    event(comment($this, 'price?', 'm-1'));
    event(comment($this, 'price please!!', 'm-2'));
    event(comment($this, 'price', 'm-3', 'fan-2'));
    event(comment($this, 'See our price list.', 'm-4', 'us', ['fromSelf' => true]));
    event(comment($this, 'The price is on the site', 'm-5', 'us', ['sentByFlow' => true]));

    $runs = $this->runs($flow);

    expect($runs)->toHaveCount(3)
        ->and($runs[1]->status)->toBe(RunStatus::Skipped)
        ->and($runs[1]->error)->toContain('already answered this person')
        ->and($inbox->sent)->toHaveCount(2);

    $this->travel(25)->hours();
    event(comment($this, 'price again', 'm-6'));

    expect($inbox->sent)->toHaveCount(3);
});

it('matches all keywords when asked, and only the chosen kinds and channels', function () {
    $inbox = $this->fakeInbox();
    $other = $this->fakeChannel($this->team);

    $flow = $this->flow($this->user, $this->team, ['type' => 'message_keyword_matched', 'config' => [
        'keywords' => ['price', 'shipping'], 'match' => 'all', 'kinds' => ['dm'], 'channel_ids' => [$this->channel->id],
    ]], [['type' => 'send_dm', 'config' => ['text' => 'Here you go']]]);

    event(comment($this, 'price?', 'm-1', 'a', ['kind' => 'dm']));
    event(comment($this, 'price and shipping?', 'm-2', 'b', ['kind' => 'comment']));
    event(comment($this, 'price and shipping?', 'm-3', 'c', ['kind' => 'dm', 'channelId' => $other->id]));
    event(comment($this, 'Shipping and PRICE?', 'm-4', 'd', ['kind' => 'dm']));

    expect($this->runs($flow))->toHaveCount(1)
        ->and($inbox->sent)->toBe([['kind' => 'dm', 'thread' => 't-1', 'message' => 'm-4', 'text' => 'Here you go', 'flow' => $flow->id]]);
});

it('reads the message through the Inbox when the event only carries IDs', function () {
    $inbox = $this->fakeInbox();
    $inbox->messages['m-9'] = comment($this, 'price?', 'm-9');

    $flow = $this->flow($this->user, $this->team, ['type' => 'message_keyword_matched', 'config' => ['keywords' => ['price'], 'kinds' => ['comment']]], [
        ['type' => 'reply_comment', 'config' => ['text' => 'On its way']],
    ]);

    event(FlowsServiceProvider::INBOX_EVENT, [(object) ['teamId' => $this->team->id, 'threadId' => 't-1', 'messageId' => 'm-9']]);
    event(FlowsServiceProvider::INBOX_EVENT, [(object) ['teamId' => $this->team->id + 999, 'threadId' => 't-1', 'messageId' => 'm-9']]);

    expect($this->runs($flow))->toHaveCount(1)->and($inbox->sent)->toHaveCount(1);
});

it('fails the run with what the Inbox said when a reply is refused', function () {
    $inbox = $this->fakeInbox();
    $inbox->error = new StepFailed('platform_error', 'Instagram only allows a private reply within 7 days.');

    $flow = $this->flow($this->user, $this->team, ['type' => 'message_keyword_matched', 'config' => ['keywords' => ['price'], 'kinds' => ['comment']]], [
        ['type' => 'send_dm', 'config' => ['text' => 'Hello']],
    ]);

    event(comment($this, 'price?'));

    expect($this->onlyRun($flow)->status)->toBe(RunStatus::Failed)
        ->and($this->onlyRun($flow)->error)->toBe('Instagram only allows a private reply within 7 days.');
});

it('cancels a waiting run of a flow that was deleted', function () {
    $flow = $this->flow($this->user, $this->team, ['type' => 'post_published', 'config' => []], [
        ['type' => 'delete_after', 'config' => ['hours' => 2]],
    ]);

    publish($this);
    $run = $this->onlyRun($flow);
    Flow::query()->whereKey($flow->id)->delete();

    $this->travel(3)->hours();
    $this->artisan('flows:run')->assertSuccessful();

    expect($run->fresh()->status)->toBe(RunStatus::Skipped)
        ->and($run->fresh()->error)->toContain('deleted')
        ->and($this->platform->deleted)->toBe([]);
});

it('deletes the history of runs that finished long ago, and leaves waiting ones alone', function () {
    $this->planFor($this->team, []);

    $flow = $this->flow($this->user, $this->team, ['type' => 'post_published', 'config' => []], [
        ['type' => 'delete_after', 'config' => ['hours' => 8000]],
    ]);

    publish($this, 'Waits for most of a year');

    $quick = $this->flow($this->user, $this->team, ['type' => 'post_published', 'config' => []], [
        ['type' => 'add_first_comment', 'config' => ['text' => 'Hi']],
    ], name: 'Quick');

    publish($this, 'Done at once');

    $this->travel(91)->days();
    $this->artisan('flows:run')->expectsOutputToContain('deleted 1 old run(s)')->assertSuccessful();

    expect($this->runs($quick))->toHaveCount(0)
        ->and(collect($this->runs($flow))->where('status', RunStatus::Waiting))->toHaveCount(2);
});
