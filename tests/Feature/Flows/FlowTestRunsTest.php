<?php

use App\Actions\Flows\PollSource;
use App\Actions\Flows\ReassignFlowActors;
use App\Actions\Flows\RetryRun;
use App\Actions\Flows\TestFlow;
use App\Connectors\Runtime\ConnectorException;
use App\Connectors\Runtime\ErrorKind;
use App\Entitlements\Feature;
use App\Entitlements\Limit;
use App\Enums\TeamRole;
use App\Flows\FlowActor;
use App\Flows\HourlyLimit;
use App\Flows\Inbox\MessageData;
use App\Flows\RunStatus;
use App\Jobs\DeliverWebhookJob;
use App\Models\AuditLog;
use App\Models\Flow;
use App\Models\FlowRun;
use App\Models\Post;
use App\Models\WebhookDelivery;
use App\Models\WebhookEndpoint;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Illuminate\Validation\ValidationException;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Feature\Flows\Support\BuildsFlows;

uses(BuildsFlows::class);

beforeEach(function () {
    $this->withoutVite();
    $this->travelTo(CarbonImmutable::parse('2026-11-18 02:00:00', 'UTC'));
    Http::preventStrayRequests();
    $this->fakeDns();

    [$this->user, $this->team] = $this->workspace();
    $this->commentingPlatform();
    $this->fakeMedia();
    $this->channel = $this->fakeChannel($this->team, ['name' => 'Ada on X']);
    $this->base = '/app/flows';
});

/** Publish a post on the test channel through the real engine. */
function goOut($test, string $text = 'Hello world'): void
{
    $post = $test->scheduled($test->user, $test->team, [$test->channel], '+1 hour', $text);
    $test->makeDue($post);
    $test->tick();
}

/** New items arrive in the feed and the feed is checked. */
function arrive($test, $source, array $items): void
{
    $test->travel(20)->minutes();
    $test->serveFeed($items);
    app(PollSource::class)->handle($source->fresh());
}

function feedFlow($test, $source, array $config = [], bool $enable = true)
{
    return $test->flow($test->user, $test->team, ['type' => 'source_item_found', 'config' => ['source_id' => $source->id]], [[
        'type' => 'create_post',
        'config' => ['mode' => 'draft', 'channel_ids' => [$test->channel->id], 'text_template' => '{{item.title}}', ...$config],
    ]], enable: $enable);
}

// --- Test run ---------------------------------------------------------------

it('says what each action would do without doing it, with a sample when the flow never ran', function () {
    $flow = $this->flow($this->user, $this->team, ['type' => 'post_published', 'config' => []], [
        ['type' => 'add_first_comment', 'config' => ['text' => 'More on {{channel.name}}: {{post.url}}']],
        ['type' => 'notify', 'delay_minutes' => 30, 'config' => ['audience' => 'admins', 'channels' => ['in_app', 'email'], 'message' => 'Out: {{post.text}}']],
    ], enable: false);

    Notification::fake();

    $run = app(TestFlow::class)->handle($this->user, $flow);

    expect($run->status)->toBe(RunStatus::Succeeded)
        ->and($run->is_test)->toBeTrue()
        ->and($run->dry_run)->toBeTrue()
        ->and($run->context['test']['from'])->toBe('sample')
        ->and($run->steps[0]['output'])->toMatchArray([
            'dry_run' => true,
            'would' => 'Would add this comment under the post on Ada on X.',
            'text' => 'More on Ada on X: https://example.com/a-sample-post',
        ])
        ->and($run->steps[1]['output']['would'])->toBe('After waiting 30 minutes: would tell the owner and admins in the app and by email.')
        ->and($run->steps[1]['output']['text'])->toBe('Out: A sample post, to show what this flow does.')
        // Nothing happened anywhere, and the flow does not count it.
        ->and($this->platform->comments)->toBe([])
        ->and($flow->fresh()->run_count)->toBe(0)
        ->and($flow->fresh()->last_run_at)->toBeNull();

    Notification::assertNothingSent();
});

it('tests with what really set the flow off last, and leaves that run and its once-a-trigger rule alone', function () {
    $flow = $this->flow($this->user, $this->team, ['type' => 'post_published', 'config' => []], [
        ['type' => 'add_first_comment', 'config' => ['text' => 'Said after: {{post.text}}']],
    ]);

    goOut($this, 'The real one');

    expect($this->platform->comments)->toHaveCount(1);

    $test = app(TestFlow::class)->handle($this->user, $flow);

    expect($test->context['test']['from'])->toBe('recent')
        ->and($test->trigger_key)->toStartWith('test:')
        ->and($test->steps[0]['output']['text'])->toBe('Said after: The real one')
        ->and($this->platform->comments)->toHaveCount(1)
        ->and($flow->fresh()->run_count)->toBe(1);
});

it('uses the newest item of the feed when the flow has not run yet, and writes no post', function () {
    $source = $this->source($this->user, $this->team, [['guid' => 'a', 'title' => 'Already there', 'link' => 'https://acme.io/a']]);
    $flow = feedFlow($this, $source, ['mode' => 'queue', 'text_template' => "{{item.title}}\n{{item.link}}"], enable: false);

    $run = app(TestFlow::class)->handle($this->user, $flow);

    expect($run->context['test']['from'])->toBe('latest')
        ->and($run->steps[0]['output']['would'])->toBe("Would write this post as {$this->user->name} and add it to the queue of Ada on X.")
        ->and($run->steps[0]['output']['text'])->toBe("Already there\nhttps://acme.io/a")
        ->and(Post::query()->count())->toBe(0);
});

it('shows in a test the failure a real run would hit first, and a condition that would hold it back', function () {
    $source = $this->source($this->user, $this->team, [['guid' => 'a', 'title' => 'Sale now on']]);

    $flow = $this->flow($this->user, $this->team, ['type' => 'source_item_found', 'config' => ['source_id' => $source->id]], [[
        'type' => 'create_post',
        'config' => ['mode' => 'draft', 'channel_ids' => [$this->channel->id], 'text_template' => '{{item.author}}'],
    ]], [['type' => 'text', 'operator' => 'contains', 'value' => 'launch']], enable: false);

    $run = app(TestFlow::class)->handle($this->user, $flow);

    expect($run->status)->toBe(RunStatus::Failed)
        ->and($run->steps[0]['error']['code'])->toBe('empty_post')
        ->and($run->context['test']['unmet_condition'])->toBeString()
        // A failed test does not move the fuse.
        ->and($flow->fresh()->consecutive_failures)->toBe(0);
});

it('runs for real only when asked to, on something real, and keeps it off the counters', function () {
    $flow = $this->flow($this->user, $this->team, ['type' => 'post_published', 'config' => []], [
        ['type' => 'add_first_comment', 'config' => ['text' => 'Again: {{post.text}}']],
    ], enable: false);

    // Nothing real yet: only a sample, which a real run cannot act on.
    expect(fn () => app(TestFlow::class)->handle($this->user, $flow, real: true))->toThrow(ValidationException::class);

    goOut($this, 'Went out');

    $run = app(TestFlow::class)->handle($this->user, $flow, real: true)->refresh();

    expect($run->status)->toBe(RunStatus::Succeeded)
        ->and($run->is_test)->toBeTrue()
        ->and($run->dry_run)->toBeFalse()
        ->and($run->context['test']['from'])->toBe('latest')
        ->and($this->platform->comments)->toHaveCount(1)
        ->and($this->platform->comments[0]['text'])->toBe('Again: Went out')
        ->and($flow->fresh()->run_count)->toBe(0)
        ->and(AuditLog::query()->where('action', 'flow.tested')->count())->toBe(1);
});

it('never lets a test stand in for an answer to a person', function () {
    $inbox = $this->fakeInbox();

    $flow = $this->flow($this->user, $this->team, ['type' => 'message_keyword_matched', 'config' => ['keywords' => ['price'], 'kinds' => ['comment']]], [
        ['type' => 'reply_comment', 'config' => ['text' => 'Hi {{message.author}}']],
    ]);

    app(TestFlow::class)->handle($this->user, $flow);

    event(new MessageData(teamId: $this->team->id, threadId: 't-1', messageId: 'm-1', kind: 'comment', channelId: $this->channel->id, text: 'The price?', authorId: 'fan-1', authorName: 'Sam'));

    $test = app(TestFlow::class)->handle($this->user, $flow);

    expect($inbox->sent)->toHaveCount(1)
        ->and($test->steps[0]['output']['would'])->toBe('Would reply to the comment of Sam on Ada on X.')
        ->and($test->subject_key)->toBeNull();

    // The same person writes again a day later: the tests did not use up anything.
    $this->travel(25)->hours();
    event(new MessageData(teamId: $this->team->id, threadId: 't-1', messageId: 'm-2', kind: 'comment', channelId: $this->channel->id, text: 'And the price now?', authorId: 'fan-1', authorName: 'Sam'));

    expect($inbox->sent)->toHaveCount(2);
});

it('tests over HTTP, asks for a confirmation before a real run, and marks tests in the history', function () {
    $flow = $this->flow($this->user, $this->team, ['type' => 'post_published', 'config' => []], [
        ['type' => 'add_first_comment', 'config' => ['text' => 'Hi']],
    ]);

    goOut($this);

    $this->actingAs($this->user)
        ->postJson("{$this->base}/{$flow->id}/test")
        ->assertCreated()
        ->assertJsonPath('run.status', 'succeeded')
        ->assertJsonPath('run.test.dry', true)
        ->assertJsonPath('run.test.from', 'recent')
        ->assertJsonPath('run.steps.0.output.dry_run', true);

    $this->postJson("{$this->base}/{$flow->id}/test", ['real' => true])->assertJsonValidationErrors('confirm');

    expect($this->platform->comments)->toHaveCount(1);

    $this->postJson("{$this->base}/{$flow->id}/test", ['real' => true, 'confirm' => true])
        ->assertCreated()
        ->assertJsonPath('run.test.dry', false);

    expect($this->platform->comments)->toHaveCount(2);

    $this->getJson("{$this->base}/{$flow->id}/runs")
        ->assertOk()
        ->assertJsonCount(3, 'data')
        // The counter of the flow is about real runs only.
        ->assertJsonPath('total', 1);

    $this->get($this->base)->assertInertia(fn (Assert $page) => $page
        ->where('flows.0.run_count', 1)
        ->where('flows.0.runs_this_week', 1));
});

it('lets only members who manage flows test and retry', function () {
    $flow = $this->flow($this->user, $this->team, ['type' => 'post_published', 'config' => []], [
        ['type' => 'add_first_comment', 'config' => ['text' => 'Hi']],
    ]);

    $this->platform->commentError = new ConnectorException(ErrorKind::Permanent, 'Refused.');
    goOut($this);
    $run = $this->onlyRun($flow);

    $viewer = $this->member($this->team, TeamRole::Viewer);

    $this->actingAs($viewer)->postJson("{$this->base}/{$flow->id}/test")->assertForbidden();
    $this->postJson("{$this->base}/{$flow->id}/runs/{$run->id}/retry")->assertForbidden();

    // A run of another workspace is not found through this one.
    [$stranger, $elsewhere] = $this->workspace();
    $this->actingAs($stranger)->postJson("/app/flows/{$flow->id}/runs/{$run->id}/retry")->assertNotFound();
});

// --- Retry ------------------------------------------------------------------

it('retries a failed run from the action that failed, without repeating what worked', function () {
    $flow = $this->flow($this->user, $this->team, ['type' => 'post_published', 'config' => []], [
        ['type' => 'notify', 'config' => ['audience' => 'creator', 'channels' => ['in_app'], 'message' => 'Out']],
        ['type' => 'add_first_comment', 'config' => ['text' => 'First!']],
    ]);

    Notification::fake();
    $this->platform->commentError = new ConnectorException(ErrorKind::Permanent, 'X refused the comment.');

    goOut($this);

    $run = $this->onlyRun($flow);

    expect($run->status)->toBe(RunStatus::Failed)
        ->and($flow->fresh()->run_count)->toBe(1)
        ->and($flow->fresh()->consecutive_failures)->toBe(1);

    $this->platform->commentError = null;

    $this->actingAs($this->user)
        ->postJson("{$this->base}/{$flow->id}/runs/{$run->id}/retry")
        ->assertOk()
        ->assertJsonPath('run.retries', 1);

    $run->refresh();

    expect($run->status)->toBe(RunStatus::Succeeded)
        ->and($run->error)->toBeNull()
        ->and($run->steps[1]['status'])->toBe('succeeded')
        ->and($this->platform->comments)->toHaveCount(1)
        // Counted once, and the success resets the fuse.
        ->and($flow->fresh()->run_count)->toBe(1)
        ->and($flow->fresh()->last_run_status)->toBe('succeeded')
        ->and($flow->fresh()->consecutive_failures)->toBe(0)
        ->and(AuditLog::query()->where('action', 'flow.run_retried')->count())->toBe(1);

    Notification::assertCount(1);

    // A run that did not fail cannot be retried.
    $this->postJson("{$this->base}/{$flow->id}/runs/{$run->id}/retry")->assertJsonValidationErrors('run');
});

it('retries a post that stayed a draft without writing a second one', function () {
    $this->planFor($this->team, [Limit::ActiveFlows->value => 3, Limit::Channels->value => 5, Limit::PostsMonthly->value => 100]);
    $source = $this->source($this->user, $this->team);
    // No queue slots yet: the post is written but cannot be queued.
    $flow = feedFlow($this, $source, ['mode' => 'queue']);

    arrive($this, $source, [['guid' => 'n-1', 'title' => 'Fresh']]);

    $run = $this->onlyRun($flow);

    expect($run->status)->toBe(RunStatus::Failed)
        ->and(Post::query()->count())->toBe(1);

    $this->dailySlots($this->channel);

    $run = app(RetryRun::class)->handle($this->user, $run)->refresh();

    expect($run->status)->toBe(RunStatus::Succeeded)
        ->and(Post::query()->count())->toBe(1)
        ->and(Post::query()->sole()->scheduled_at)->not->toBeNull();
});

// --- The hourly limit: feed items wait --------------------------------------

it('makes feed items beyond the hourly limit wait and runs them later, in order', function () {
    config(['flows.max_runs_per_hour' => 2]);

    $source = $this->source($this->user, $this->team);
    $flow = feedFlow($this, $source);

    arrive($this, $source, [
        ['guid' => 'n-4', 'title' => 'Four'],
        ['guid' => 'n-3', 'title' => 'Three'],
        ['guid' => 'n-2', 'title' => 'Two'],
        ['guid' => 'n-1', 'title' => 'One'],
    ]);

    $runs = $this->runs($flow);

    expect($runs)->toHaveCount(4)
        ->and(collect($runs)->where('status', RunStatus::Succeeded)->count())->toBe(2)
        ->and(collect($runs)->where('status', RunStatus::Pending)->count())->toBe(2)
        ->and(collect($runs)->where('status', RunStatus::Skipped)->count())->toBe(0)
        ->and(Post::query()->orderBy('created_at')->orderBy('id')->pluck('body')->all())->toBe(['One', 'Two']);

    $waiting = collect($runs)->where('status', RunStatus::Pending)->values();

    expect($waiting[0]->admitted_at)->toBeNull()
        ->and($waiting[0]->resume_at->greaterThan(now()->addMinutes(55)))->toBeTrue();

    // The page says they wait.
    $shown = $this->actingAs($this->user)->getJson("{$this->base}/{$flow->id}/runs")->assertOk()->json('data');

    expect(collect($shown)->where('held', true)->count())->toBe(2)
        ->and(collect($shown)->where('held', true)->pluck('status')->unique()->all())->toBe(['running']);

    // Too early: the scheduler finds nothing to do.
    $this->travel(30)->minutes();
    $this->artisan('flows:run')->assertSuccessful();

    expect(Post::query()->count())->toBe(2);

    // An hour on, the places are free again.
    $this->travel(35)->minutes();
    $this->artisan('flows:run')->assertSuccessful();

    expect(Post::query()->orderBy('created_at')->orderBy('id')->pluck('body')->all())->toBe(['One', 'Two', 'Three', 'Four'])
        ->and(collect($this->runs($flow))->where('status', RunStatus::Succeeded)->count())->toBe(4)
        ->and(HourlyLimit::used($flow->id))->toBe(2);
});

it('puts a waiting run down again when the hour is still full at its time', function () {
    config(['flows.max_runs_per_hour' => 1]);

    $source = $this->source($this->user, $this->team);
    $flow = feedFlow($this, $source);

    arrive($this, $source, [['guid' => 'n-2', 'title' => 'Two'], ['guid' => 'n-1', 'title' => 'One']]);

    $held = collect($this->runs($flow))->firstWhere('status', RunStatus::Pending);

    // Its time is forced early while the place is still taken.
    $held->forceFill(['resume_at' => now()->subMinutes(2)])->save();
    $this->artisan('flows:run')->assertSuccessful();

    $held->refresh();

    expect($held->status)->toBe(RunStatus::Pending)
        ->and($held->admitted_at)->toBeNull()
        ->and($held->resume_at->isFuture())->toBeTrue()
        ->and(Post::query()->count())->toBe(1);
});

it('still skips other kinds of runs beyond the hourly limit', function () {
    config(['flows.max_runs_per_hour' => 1]);

    $flow = $this->flow($this->user, $this->team, ['type' => 'post_published', 'config' => []], [
        ['type' => 'add_first_comment', 'config' => ['text' => 'Hi']],
    ]);

    goOut($this, 'One');
    goOut($this, 'Two');

    $runs = $this->runs($flow);

    expect($runs[1]->status)->toBe(RunStatus::Skipped)
        ->and($runs[1]->error)->toContain('1 times in the last hour');
});

// --- Who a flow acts as -----------------------------------------------------

it('acts as the member it was given, and only takes members who may manage flows', function () {
    $editor = $this->member($this->team, TeamRole::Editor);
    $viewer = $this->member($this->team, TeamRole::Viewer);
    $source = $this->source($this->user, $this->team);

    $input = [
        'name' => 'Blog to drafts',
        'trigger' => ['type' => 'source_item_found', 'config' => ['source_id' => $source->id]],
        'conditions' => [],
        'actions' => [['type' => 'create_post', 'delay_minutes' => 0, 'config' => ['mode' => 'draft', 'channel_ids' => [$this->channel->id], 'text_template' => '{{item.title}}']]],
        'enabled' => true,
    ];

    $this->actingAs($this->user)->post($this->base, [...$input, 'acts_as' => $viewer->id])->assertSessionHasErrors('acts_as');

    $this->post($this->base, [...$input, 'acts_as' => $editor->id])->assertSessionHasNoErrors();

    $flow = Flow::query()->where('team_id', $this->team->id)->sole();

    expect($flow->acts_as)->toBe($editor->id)
        ->and($flow->created_by)->toBe($this->user->id);

    $this->get($this->base)->assertInertia(fn (Assert $page) => $page
        ->where('flows.0.acts_as', ['id' => $editor->id, 'name' => $editor->name, 'stand_in' => false])
        ->has('members', 2));

    arrive($this, $source, [['guid' => 'n-1', 'title' => 'Written by the editor']]);

    expect(Post::query()->sole()->author_id)->toBe($editor->id);

    // Left alone on a save that does not name anyone.
    $this->put("{$this->base}/{$flow->id}", [...$input, 'name' => 'Renamed'])->assertSessionHasNoErrors();

    expect($flow->fresh()->acts_as)->toBe($editor->id);
});

it('makes a new flow act as whoever made it', function () {
    $editor = $this->member($this->team, TeamRole::Editor);

    $flow = $this->flow($editor, $this->team, ['type' => 'post_published', 'config' => []], [
        ['type' => 'add_first_comment', 'config' => ['text' => 'Hi']],
    ], enable: false);

    expect($flow->acts_as)->toBe($editor->id)
        ->and(FlowActor::for($flow->setRelation('team', $this->team))?->id)->toBe($editor->id);
});

it('hands a flow to the owner when the member it acts as leaves or loses the right, and says so', function () {
    $editor = $this->member($this->team, TeamRole::Editor);
    $leaver = $this->member($this->team, TeamRole::Admin);

    $mine = $this->flow($this->user, $this->team, ['type' => 'post_published', 'config' => []], [['type' => 'add_first_comment', 'config' => ['text' => 'Hi']]], enable: false, name: 'Mine');
    $demoted = $this->flow($editor, $this->team, ['type' => 'post_published', 'config' => []], [['type' => 'add_first_comment', 'config' => ['text' => 'Hi']]], enable: false, name: 'Demoted');
    $left = $this->flow($leaver, $this->team, ['type' => 'post_published', 'config' => []], [['type' => 'add_first_comment', 'config' => ['text' => 'Hi']]], enable: false, name: 'Left');

    expect(app(ReassignFlowActors::class)->handle())->toBe(0);

    $this->team->members()->updateExistingPivot($editor->id, ['role' => TeamRole::Viewer->value]);
    $this->team->memberships()->where('user_id', $leaver->id)->delete();

    // Until it is written down, the page already says who stands in.
    $this->actingAs($this->user)->get($this->base)->assertInertia(fn (Assert $page) => $page
        ->where('flows.0.acts_as', ['id' => $this->user->id, 'name' => $this->user->name, 'stand_in' => true]));

    $this->artisan('flows:run')->assertSuccessful();

    expect($demoted->fresh()->acts_as)->toBe($this->user->id)
        ->and($left->fresh()->acts_as)->toBe($this->user->id)
        ->and($mine->fresh()->acts_as)->toBe($this->user->id)
        ->and(AuditLog::query()->where('action', 'flow.reassigned')->count())->toBe(2);

    $this->get($this->base)->assertInertia(fn (Assert $page) => $page
        ->where('flows.0.acts_as.stand_in', false)
        ->where('flows.0.acts_as.id', $this->user->id));

    // Nothing left to hand over.
    expect(app(ReassignFlowActors::class)->handle())->toBe(0);
});

// --- Webhook events ---------------------------------------------------------

it('tells webhook endpoints when a run succeeded or failed, and never about a test', function () {
    $this->planFor($this->team, [Feature::Api->value => true, Limit::ActiveFlows->value => 3, Limit::Channels->value => 5, Limit::PostsMonthly->value => 100]);
    app()->forgetScopedInstances();
    Queue::fake([DeliverWebhookJob::class]);

    $hook = WebhookEndpoint::factory()->events(['flow_run.succeeded', 'flow_run.failed'])->create(['team_id' => $this->team->id]);

    $flow = $this->flow($this->user, $this->team, ['type' => 'post_published', 'config' => []], [
        ['type' => 'add_first_comment', 'config' => ['text' => 'Hi']],
    ]);

    goOut($this, 'Works');

    $this->platform->commentError = new ConnectorException(ErrorKind::Permanent, 'X refused the comment.');
    goOut($this, 'Fails');

    app(TestFlow::class)->handle($this->user, $flow);

    $sent = WebhookDelivery::query()->where('webhook_endpoint_id', $hook->id)->oldest()->orderBy('id')->get();

    expect($sent->pluck('event_type')->all())->toBe(['flow_run.succeeded', 'flow_run.failed']);

    $failed = json_decode($sent[1]->payload, true, 512, JSON_THROW_ON_ERROR);
    $run = FlowRun::query()->where('flow_id', $flow->id)->where('status', RunStatus::Failed->value)->sole();

    expect($failed['type'])->toBe('flow_run.failed')
        ->and($failed['data']['flow_run'])->toMatchArray([
            'id' => $run->id,
            'flow_id' => $flow->id,
            'status' => 'failed',
        ])
        ->and($failed['data']['flow_run']['trigger']['type'])->toBe('post_published')
        ->and($failed['data']['flow_run']['steps'][0])->toMatchArray([
            'index' => 0,
            'type' => 'add_first_comment',
            'status' => 'failed',
        ])
        ->and($failed['data']['flow_run']['steps'][0]['error']['message'])->toContain('refused')
        ->and($failed['data']['flow_run']['finished_at'])->toEndWith('Z');
});

// --- The Inbox is part of a plan --------------------------------------------

it('does not switch on, set off or carry out a flow that needs the Inbox when the plan has none', function () {
    $this->planFor($this->team, [Limit::ActiveFlows->value => 5, Limit::Channels->value => 5, Limit::PostsMonthly->value => 100]);
    $inbox = $this->fakeInbox();
    $said = fn (string $id) => new MessageData(teamId: $this->team->id, threadId: 't-1', messageId: $id, kind: 'comment', channelId: $this->channel->id, text: 'The price?', authorId: "fan-{$id}", authorName: 'Sam');

    $flow = $this->flow($this->user, $this->team, ['type' => 'message_keyword_matched', 'config' => ['keywords' => ['price'], 'kinds' => ['comment']]], [
        ['type' => 'reply_comment', 'config' => ['text' => 'Hi {{message.author}}']],
    ]);

    event($said('m-1'));

    expect($inbox->sent)->toHaveCount(1);

    // A run is waiting when the workspace loses the Inbox.
    $waiting = $this->flow($this->user, $this->team, ['type' => 'message_keyword_matched', 'config' => ['keywords' => ['price'], 'kinds' => ['comment']]], [
        ['type' => 'send_dm', 'delay_minutes' => 30, 'config' => ['text' => 'Later']],
    ], name: 'Later');

    event($said('m-2'));

    expect($this->onlyRun($waiting)->status)->toBe(RunStatus::Waiting);

    $this->allowInbox($this->team, false);

    // Nothing new is set off.
    event($said('m-3'));

    expect($this->runs($flow))->toHaveCount(2)
        ->and($inbox->sent)->toHaveCount(2);

    // What was waiting fails with the reason instead of speaking.
    $this->travel(31)->minutes();
    $this->artisan('flows:run')->assertSuccessful();

    $run = $this->onlyRun($waiting);

    expect($run->status)->toBe(RunStatus::Failed)
        ->and($run->steps[0]['error']['code'])->toBe('inbox_not_in_plan')
        ->and($run->error)->toContain('not part of the plan')
        ->and($inbox->sent)->toHaveCount(2);

    // It cannot be switched on, and the page says why and where to change the plan.
    $paused = $this->flow($this->user, $this->team, ['type' => 'message_keyword_matched', 'config' => ['keywords' => ['price'], 'kinds' => ['comment']]], [
        ['type' => 'reply_comment', 'config' => ['text' => 'Hi']],
    ], enable: false, name: 'Off');

    $this->actingAs($this->user)->from($this->base)->post("{$this->base}/{$paused->id}/enable")->assertSessionHasErrors('flow');

    expect(session('errors')->first('flow'))->toContain('not part of the plan')
        ->and($paused->fresh()->status->value)->toBe('paused');

    $this->get($this->base)->assertInertia(fn (Assert $page) => $page
        ->where('catalog.inbox_available', false)
        ->where('catalog.inbox_refusal', fn (string $why) => str_contains($why, 'not part of the plan'))
        ->where('upgrade_url', fn (string $url) => str_ends_with($url, '#plans')));

    // Saving a flow that is on and needs the Inbox pauses it.
    $this->put("{$this->base}/{$flow->id}", [
        'name' => 'Renamed',
        'trigger' => ['type' => 'message_keyword_matched', 'config' => ['keywords' => ['price'], 'kinds' => ['comment']]],
        'conditions' => [],
        'actions' => [['type' => 'reply_comment', 'delay_minutes' => 0, 'config' => ['text' => 'Hi']]],
    ])->assertSessionHasNoErrors();

    expect($flow->fresh()->status->value)->toBe('paused')
        ->and($flow->fresh()->paused_reason)->toContain('not part of the plan');

    // A flow that does not need the Inbox is not touched by any of this.
    $plain = $this->flow($this->user, $this->team, ['type' => 'post_published', 'config' => []], [['type' => 'add_first_comment', 'config' => ['text' => 'Hi']]], name: 'Plain');
    goOut($this);

    expect($this->onlyRun($plain)->status)->toBe(RunStatus::Succeeded);
});
