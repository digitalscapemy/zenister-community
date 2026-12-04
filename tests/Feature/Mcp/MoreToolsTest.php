<?php

use App\Entitlements\Entitlements;
use App\Entitlements\Feature;
use App\Entitlements\Limit;
use App\Enums\TeamRole;
use App\Jobs\Inbox\SendInboxReplyJob;
use App\Mcp\OAuth\Scopes;
use App\Mcp\Tools\CreateBatch;
use App\Mcp\Tools\CreateMediaUploadLink;
use App\Mcp\Tools\CreatePost;
use App\Mcp\Tools\GetBatch;
use App\Mcp\Tools\GetFlowRuns;
use App\Mcp\Tools\GetInsightsOverview;
use App\Mcp\Tools\GetNextSlots;
use App\Mcp\Tools\GetPostInsights;
use App\Mcp\Tools\GetQueueSlots;
use App\Mcp\Tools\GetThreadMessages;
use App\Mcp\Tools\GetWorkspace;
use App\Mcp\Tools\ListFlows;
use App\Mcp\Tools\ListThreads;
use App\Mcp\Tools\QueuePost;
use App\Mcp\Tools\ReplyToThread;
use App\Mcp\Tools\ScheduleBatch;
use App\Mcp\Tools\SetFlowEnabled;
use App\Mcp\Tools\SetQueueSlots;
use App\Models\BatchImport;
use App\Models\Flow;
use App\Models\InboxMessage;
use App\Models\InboxNote;
use App\Models\InboxThread;
use App\Models\Post;
use App\Models\QueueSlot;
use App\Support\SafeHttp;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Tests\Feature\Flows\Support\BuildsFlows;
use Tests\Feature\Inbox\Support\UsesInbox;
use Tests\Feature\Insights\SeedsInsights;
use Tests\Feature\Mcp\Support\UsesMcp;
use Tests\Feature\Posts\Support\RealChannels;

uses(UsesMcp::class, RealChannels::class, UsesInbox::class, SeedsInsights::class, BuildsFlows::class);

/*
| The tools for the queue, batches, the inbox, insights, flows and the
| media upload link: what each does, and that the scope, the role and the
| plan are asked every time.
*/

beforeEach(function () {
    // A Wednesday, 10:00 in Kuala Lumpur.
    $this->travelTo(CarbonImmutable::parse('2026-11-18 02:00:00', 'UTC'));
    Http::preventStrayRequests();
    $this->fakeDns();

    [$this->user, $this->team] = $this->workspace();
    $this->team->forceFill(['timezone' => 'Asia/Kuala_Lumpur'])->save();

    // A plan with everything, as an admin's override gives it.
    $this->everything = function (array $without = []) {
        $this->planFor($this->team->refresh(), [
            Feature::Mcp->value => true,
            Feature::Inbox->value => true,
            Feature::Insights->value => true,
            Limit::ApiCallsMonthly->value => null,
            Limit::PostsMonthly->value => null,
            Limit::ActiveFlows->value => 5,
            Limit::InsightsHistoryDays->value => 365,
            'connectors' => '*',
            ...array_fill_keys($without, false),
        ]);
        app(Entitlements::class)->flush();
    };
    ($this->everything)();

    $this->fakePlatform();
    $this->fakeMedia();
    $this->channel = $this->fakeChannel($this->team, ['name' => 'Ada on X', 'handle' => '@ada']);

    $this->actingThroughMcp($this->user, $this->team);
    $this->as = fn (TeamRole $role, ?array $scopes = null) => $this->actingThroughMcp($this->member($this->team, $role), $this->team, $scopes);
});

afterEach(fn () => SafeHttp::resolveUsing(null));

/*
| Queue
*/
it('sets, reads and uses a channel\'s queue', function () {
    $this->tool(GetNextSlots::class, ['channel' => $this->channel->id])
        ->assertHasErrors()->assertStructuredContentPath('code', 'no_queue_slots');

    $this->tool(SetQueueSlots::class, ['channel' => '@ada', 'slots' => [['weekday' => 4, 'time' => '09:00'], ['weekday' => 5, 'time' => '09:00']]])
        ->assertOk()
        ->assertStructuredContentPath('slots', [['weekday' => 4, 'time' => '09:00'], ['weekday' => 5, 'time' => '09:00']])
        ->assertStructuredContentPath('timezone', 'Asia/Kuala_Lumpur');

    $this->tool(GetQueueSlots::class, ['channel' => $this->channel->id])
        ->assertOk()
        ->assertStructuredContentPath('waiting', 0)
        ->assertStructuredContentPath('next.0.local_time', '2026-11-19T09:00:00+08:00');

    $this->tool(GetNextSlots::class, ['channel' => $this->channel->id, 'count' => 1])
        ->assertOk()->assertStructuredContentPath('data', [['at' => '2026-11-19T01:00:00+00:00', 'local_time' => '2026-11-19T09:00:00+08:00']]);

    // A new post straight into the queue, and a draft added to it afterwards.
    $this->tool(CreatePost::class, ['text' => 'First in line', 'channels' => [$this->channel->id], 'schedule' => ['mode' => 'queue']])
        ->assertOk()->assertStructuredContentPath('status', 'scheduled')->assertStructuredContentPath('local_time', '2026-11-19T09:00:00+08:00');

    $draft = $this->draft($this->user, $this->team, [$this->channel], 'Second in line');

    $this->tool(QueuePost::class, ['post_id' => $draft->id])
        ->assertOk()->assertStructuredContentPath('local_time', '2026-11-20T09:00:00+08:00');

    $this->tool(GetQueueSlots::class, ['channel' => $this->channel->id])->assertStructuredContentPath('waiting', 2);
});

it('asks the scope and the role before the queue is read or changed', function () {
    $this->actingThroughMcp($this->user, $this->team, [Scopes::CHANNELS_READ]);

    $this->tool(GetQueueSlots::class, ['channel' => $this->channel->id])->assertOk();
    $this->tool(SetQueueSlots::class, ['channel' => $this->channel->id, 'slots' => []])
        ->assertHasErrors()->assertStructuredContentPath('code', 'insufficient_scope')->assertStructuredContentPath('required_scope', 'channels:write');

    // A contributor may not configure channels, and may not schedule.
    ($this->as)(TeamRole::Contributor);

    $this->tool(SetQueueSlots::class, ['channel' => $this->channel->id, 'slots' => [['weekday' => 1, 'time' => '09:00']]])
        ->assertHasErrors()->assertStructuredContentPath('code', 'role_forbidden');

    $draft = $this->draft($this->user, $this->team, [$this->channel]);

    $this->tool(QueuePost::class, ['post_id' => $draft->id])->assertHasErrors()->assertStructuredContentPath('code', 'role_forbidden');
    $this->tool(CreatePost::class, ['text' => 'Hi', 'channels' => [$this->channel->id], 'schedule' => ['mode' => 'queue']])
        ->assertHasErrors()->assertStructuredContentPath('code', 'role_forbidden');

    expect(QueueSlot::query()->count())->toBe(0)->and(Post::query()->where('status', 'scheduled')->count())->toBe(0);
});

/*
| Batches
*/
it('checks a batch without scheduling, then schedules it when asked', function () {
    $response = $this->tool(CreateBatch::class, [
        'name' => 'December',
        'channels' => ['@ada'],
        'rows' => [
            ['text' => 'First', 'scheduled_at' => '2026-12-01T09:00:00+08:00'],
            ['text' => 'Second', 'scheduled_at' => '2026-12-02T09:00'],
            ['text' => str_repeat('x', 400), 'scheduled_at' => '2026-12-03T09:00'],
        ],
    ])->assertOk()
        ->assertSee('Nothing is scheduled yet')
        ->assertStructuredContentPath('status', 'ready')
        ->assertStructuredContentPath('counts.valid', 2)
        ->assertStructuredContentPath('counts.invalid', 1)
        ->assertStructuredContentPath('problem_rows.0.row', 3)
        ->assertStructuredContentPath('problem_rows.0.issues.0.code', 'text_too_long');

    $batch = BatchImport::query()->sole();

    expect(Post::query()->count())->toBe(0);

    $this->tool(GetBatch::class, ['batch_id' => $batch->id])->assertOk()->assertStructuredContentPath('id', $batch->id)->assertStructuredContentPath('counts.total', 3);

    // The queue runs in line here: the rows are posts when the answer comes back.
    $this->tool(ScheduleBatch::class, ['batch_id' => $batch->id])->assertOk();

    expect(Post::query()->where('origin', 'batch')->count())->toBe(2);

    $this->tool(GetBatch::class, ['batch_id' => $batch->id])->assertStructuredContentPath('counts.scheduled', 2)->assertStructuredContentPath('counts.invalid', 1);
});

it('writes nothing for a batch with an unclear channel, and keeps batches to who may use them', function () {
    $this->fakeChannel($this->team, ['name' => 'Second X', 'handle' => '@second']);

    $this->tool(CreateBatch::class, ['channels' => ['x'], 'rows' => [['text' => 'Hi']]])
        ->assertHasErrors()->assertStructuredContentPath('code', 'ambiguous_channel');

    expect(BatchImport::query()->count())->toBe(0);

    $this->tool(CreateBatch::class, ['channels' => [$this->channel->id], 'rows' => [['text' => 'Hi', 'scheduled_at' => '2026-12-01T09:00']]])->assertOk();
    $batch = BatchImport::query()->sole();

    // Another member who may only write drafts: the owner's batch is not theirs to see, and they cannot schedule their own.
    ($this->as)(TeamRole::Contributor);

    $this->tool(GetBatch::class, ['batch_id' => $batch->id])->assertHasErrors()->assertStructuredContentPath('code', 'not_found');
    $this->tool(ScheduleBatch::class, ['batch_id' => $batch->id])->assertHasErrors()->assertStructuredContentPath('code', 'not_found');

    $this->tool(CreateBatch::class, ['channels' => [$this->channel->id], 'schedule' => true, 'rows' => [['text' => 'Mine', 'scheduled_at' => '2026-12-01T09:00']]])
        ->assertHasErrors()->assertStructuredContentPath('code', 'role_forbidden');

    ($this->as)(TeamRole::Viewer);
    $this->tool(CreateBatch::class, ['rows' => [['text' => 'Hi']]])->assertHasErrors()->assertStructuredContentPath('code', 'role_forbidden');

    $this->actingThroughMcp($this->user, $this->team, [Scopes::POSTS_READ]);
    $this->tool(CreateBatch::class, ['rows' => [['text' => 'Hi']]])->assertHasErrors()->assertStructuredContentPath('code', 'insufficient_scope');

    expect(Post::query()->count())->toBe(0);
});

/*
| Inbox
*/
it('lists and reads conversations and replies through the reply action', function () {
    Queue::fake([SendInboxReplyJob::class]);

    $page = $this->facebookPage($this->team);
    $thread = InboxThread::factory()->on($page)->create(['last_message_preview' => 'What time do you open?']);
    InboxMessage::factory()->in($thread)->create(['external_id' => $thread->external_thread_id, 'body' => 'What time do you open?', 'sent_at' => $thread->last_message_at]);
    InboxNote::query()->create(['team_id' => $this->team->id, 'thread_id' => $thread->id, 'author_id' => $this->user->id, 'body' => 'A regular.']);
    InboxThread::factory()->on($page)->done()->create();

    $this->tool(ListThreads::class)
        ->assertOk()
        ->assertStructuredContentPath('data.0.id', $thread->id)
        ->assertStructuredContentPath('data.0.kind', 'comment')
        ->assertStructuredContentPath('data.0.unread', true)
        ->assertStructuredContentPath('data.0.channel.channel_id', $page->id)
        ->assertStructuredContentPath('next_cursor', null);

    // Only the open one.
    $this->tool(ListThreads::class)->assertStructuredContentCount(1, 'data');
    $this->tool(ListThreads::class, ['status' => 'done'])->assertStructuredContentCount(1, 'data');

    $this->tool(GetThreadMessages::class, ['thread_id' => $thread->id])
        ->assertOk()
        ->assertStructuredContentPath('thread.id', $thread->id)
        ->assertStructuredContentPath('thread.can_reply', true)
        ->assertStructuredContentPath('messages.0.kind', 'inbound')
        ->assertStructuredContentPath('messages.0.text', 'What time do you open?')
        ->assertStructuredContentPath('messages.1.kind', 'note');

    // Reading through a tool does not read it for the team.
    expect($thread->fresh()->unread_count)->toBe(1);

    $this->tool(ReplyToThread::class, ['thread_id' => $thread->id, 'text' => 'We open at eight.', 'mark_done' => true])
        ->assertOk()
        ->assertStructuredContentPath('message.kind', 'outbound')
        ->assertStructuredContentPath('message.status', 'sending')
        ->assertStructuredContentPath('message.text', 'We open at eight.');

    Queue::assertPushed(SendInboxReplyJob::class, 1);

    $reply = InboxMessage::query()->where('direction', InboxMessage::OUT)->sole();

    expect($reply->sent_via)->toBe('mcp')->and($reply->sent_by)->toBe($this->user->id)->and($thread->fresh()->status->value)->toBe('done');
});

it('shows which comment a reply answers and replies under the one an agent names', function () {
    Queue::fake([SendInboxReplyJob::class]);

    $page = $this->facebookPage($this->team);
    $thread = InboxThread::factory()->on($page)->create();
    $first = InboxMessage::factory()->in($thread)->create(['external_id' => 'c1', 'body' => 'What time do you open?', 'sent_at' => now()->subHour()]);
    InboxMessage::factory()->in($thread)->create(['external_id' => 'c2', 'parent_external_id' => 'c1', 'body' => 'Same question', 'sent_at' => now()->subMinutes(5)]);

    $this->tool(GetThreadMessages::class, ['thread_id' => $thread->id])
        ->assertOk()
        ->assertStructuredContentPath('messages.0.platform_message_id', 'c1')
        ->assertStructuredContentPath('messages.0.in_reply_to_platform_message_id', null)
        ->assertStructuredContentPath('messages.1.platform_message_id', 'c2')
        ->assertStructuredContentPath('messages.1.in_reply_to_platform_message_id', 'c1');

    // Without a message named it answers the newest; named, the one asked for.
    $this->tool(ReplyToThread::class, ['thread_id' => $thread->id, 'text' => 'At eight.', 'message_id' => $first->id])->assertOk();

    expect(InboxMessage::query()->where('direction', InboxMessage::OUT)->sole()->parent_external_id)->toBe('c1');

    $other = InboxThread::factory()->on($page)->create();
    $elsewhere = InboxMessage::factory()->in($other)->create(['external_id' => 'x1']);

    $this->tool(ReplyToThread::class, ['thread_id' => $thread->id, 'text' => 'Hi', 'message_id' => $elsewhere->id])
        ->assertHasErrors()->assertStructuredContentPath('code', 'validation_failed');
    $this->tool(ReplyToThread::class, ['thread_id' => $thread->id, 'text' => 'Hi', 'message_id' => 'nope'])
        ->assertHasErrors()->assertStructuredContentPath('code', 'validation_failed');

    Queue::assertPushed(SendInboxReplyJob::class, 1);
});

it('keeps the inbox behind its scopes, the role and the plan', function () {
    Queue::fake([SendInboxReplyJob::class]);

    $thread = InboxThread::factory()->on($this->facebookPage($this->team))->create();
    $reply = ['thread_id' => $thread->id, 'text' => 'Hello'];

    $this->actingThroughMcp($this->user, $this->team, [Scopes::POSTS_READ, Scopes::POSTS_WRITE]);
    $this->tool(ListThreads::class)->assertHasErrors()->assertStructuredContentPath('code', 'insufficient_scope')->assertStructuredContentPath('required_scope', 'inbox:read');

    $this->actingThroughMcp($this->user, $this->team, [Scopes::INBOX_READ]);
    $this->tool(GetThreadMessages::class, ['thread_id' => $thread->id])->assertOk();
    $this->tool(ReplyToThread::class, $reply)->assertHasErrors()->assertStructuredContentPath('code', 'insufficient_scope')->assertStructuredContentPath('required_scope', 'inbox:write');

    // A contributor reads the inbox and may not reply, whatever the token allows.
    ($this->as)(TeamRole::Contributor);
    $this->tool(ListThreads::class)->assertOk();
    $this->tool(ReplyToThread::class, $reply)->assertHasErrors()->assertStructuredContentPath('code', 'role_forbidden');

    // A conversation of another workspace does not exist here.
    [$stranger, $other] = $this->workspace();
    $this->planFor($other, [Feature::Mcp->value => true, Feature::Inbox->value => true, Limit::ApiCallsMonthly->value => null]);
    $this->actingThroughMcp($stranger, $other);
    $this->tool(GetThreadMessages::class, ['thread_id' => $thread->id])->assertHasErrors()->assertStructuredContentPath('code', 'not_found');
    $this->tool(ReplyToThread::class, $reply)->assertHasErrors()->assertStructuredContentPath('code', 'not_found');

    // Without the Inbox in the plan nothing of it is read or sent.
    ($this->everything)([Feature::Inbox->value]);
    $this->actingThroughMcp($this->user, $this->team);

    foreach ([[ListThreads::class, []], [GetThreadMessages::class, ['thread_id' => $thread->id]], [ReplyToThread::class, $reply]] as [$tool, $arguments]) {
        $this->tool($tool, $arguments)
            ->assertHasErrors()
            ->assertStructuredContentPath('code', 'feature_not_in_plan')
            ->assertStructuredContentPath('feature', 'inbox')
            ->assertStructuredContentPath('upgrade_url', url("/settings/workspaces/{$this->team->slug}/billing").'#plans');
    }

    Queue::assertNothingPushed();
    expect(InboxMessage::query()->where('direction', InboxMessage::OUT)->count())->toBe(0);
});

/*
| Insights
*/
it('reads the overview and the posts of a period', function () {
    $channel = $this->insightsChannel($this->team, 'bluesky', ['external_id' => 'did:plc:1', 'name' => 'Ada on Bluesky']);

    $this->channelDay($channel, '2026-11-16', ['impressions' => 400, 'engagement' => 30, 'followers' => 990]);
    $this->channelDay($channel, '2026-11-17', ['impressions' => 600, 'engagement' => 50, 'followers' => 1000]);

    $first = $this->publishedTarget($channel, '1', '2026-11-16 03:00:00', 'Launch day');
    $second = $this->publishedTarget($channel, '2', '2026-11-17 03:00:00', 'Second post');
    $this->publishedTarget($channel, '3', '2026-11-17 05:00:00', 'A test post', livemode: false);
    $this->latestMetrics($first, ['impressions' => 700, 'engagement' => 60]);
    $this->latestMetrics($second, ['impressions' => 300, 'engagement' => 20]);

    $this->tool(GetInsightsOverview::class, ['range' => '7d'])
        ->assertOk()
        ->assertStructuredContentPath('from', '2026-11-12')
        ->assertStructuredContentPath('to', '2026-11-18')
        ->assertStructuredContentPath('timezone', 'Asia/Kuala_Lumpur')
        ->assertStructuredContentPath('totals.impressions', 1000)
        ->assertStructuredContentPath('totals.clicks', null)
        ->assertStructuredContentPath('posts_published', 2)
        ->assertStructuredContentPath('channels.0.channel_id', $channel->id)
        ->assertStructuredContentPath('channels.0.name', 'Ada on Bluesky');

    $this->tool(GetInsightsOverview::class, ['from' => '2026-11-17', 'to' => '2026-11-17', 'channel' => $channel->id, 'daily' => true])
        ->assertOk()->assertStructuredContentPath('totals.impressions', 600)->assertStructuredContentPath('daily.0.date', '2026-11-17');

    $this->tool(GetPostInsights::class, ['sort' => 'impressions', 'limit' => 1])
        ->assertOk()
        ->assertStructuredContentPath('total', 2)
        ->assertStructuredContentPath('data.0.post_id', $first->post_id)
        ->assertStructuredContentPath('data.0.metrics.impressions', 700)
        ->assertStructuredContentPath('data.0.channel', 'Ada on Bluesky');

    $this->tool(GetInsightsOverview::class, ['range' => '7d', 'from' => '2026-11-01', 'to' => '2026-11-02'])->assertHasErrors()->assertStructuredContentPath('code', 'validation_failed');
    $this->tool(GetInsightsOverview::class, ['from' => '2026-11-01'])->assertHasErrors()->assertStructuredContentPath('code', 'validation_failed');
});

it('keeps insights behind the scope and the plan', function () {
    $this->actingThroughMcp($this->user, $this->team, [Scopes::POSTS_READ]);
    $this->tool(GetInsightsOverview::class)->assertHasErrors()->assertStructuredContentPath('code', 'insufficient_scope')->assertStructuredContentPath('required_scope', 'insights:read');

    ($this->everything)([Feature::Insights->value]);
    $this->actingThroughMcp($this->user, $this->team);

    foreach ([GetInsightsOverview::class, GetPostInsights::class] as $tool) {
        $this->tool($tool)->assertHasErrors()->assertStructuredContentPath('code', 'feature_not_in_plan')->assertStructuredContentPath('feature', 'insights');
    }
});

/*
| Flows
*/
it('lists flows, shows their runs and switches them on and off', function () {
    $flow = $this->flow($this->user, $this->team, ['type' => 'post_failed', 'config' => ['channel_ids' => []]], [['type' => 'send_webhook', 'config' => ['url' => 'https://hooks.example.com/failed']]], enable: false, name: 'Tell me');

    $this->tool(ListFlows::class)
        ->assertOk()
        ->assertStructuredContentPath('data.0.id', $flow->id)
        ->assertStructuredContentPath('data.0.name', 'Tell me')
        ->assertStructuredContentPath('data.0.status', 'paused')
        ->assertStructuredContentPath('data.0.trigger.type', 'post_failed')
        ->assertStructuredContentPath('data.0.actions.0.type', 'send_webhook');

    // The secret that signs a flow's webhook calls never leaves through a tool.
    $this->tool(ListFlows::class)->assertStructuredContentMissingPath('data.0.signing_secret')->assertDontSee((string) $flow->signing_secret);

    $this->tool(GetFlowRuns::class, ['flow_id' => $flow->id])->assertOk()->assertStructuredContentPath('flow.id', $flow->id)->assertStructuredContentPath('runs', []);

    $this->tool(SetFlowEnabled::class, ['flow_id' => $flow->id, 'enabled' => true])->assertOk()->assertStructuredContentPath('status', 'active');
    $this->tool(SetFlowEnabled::class, ['flow_id' => $flow->id, 'enabled' => false])->assertOk()->assertStructuredContentPath('status', 'paused');

    // Only who may manage flows switches them; a token without the scope does not either.
    ($this->as)(TeamRole::Contributor);
    $this->tool(ListFlows::class)->assertOk();
    $this->tool(SetFlowEnabled::class, ['flow_id' => $flow->id, 'enabled' => true])->assertHasErrors()->assertStructuredContentPath('code', 'role_forbidden');

    $this->actingThroughMcp($this->user, $this->team, [Scopes::FLOWS_READ]);
    $this->tool(SetFlowEnabled::class, ['flow_id' => $flow->id, 'enabled' => true])->assertHasErrors()->assertStructuredContentPath('code', 'insufficient_scope');

    [$stranger, $other] = $this->mcpWorkspace();
    $this->actingThroughMcp($stranger, $other);
    $this->tool(GetFlowRuns::class, ['flow_id' => $flow->id])->assertHasErrors()->assertStructuredContentPath('code', 'not_found');
    $this->tool(SetFlowEnabled::class, ['flow_id' => $flow->id, 'enabled' => true])->assertHasErrors()->assertStructuredContentPath('code', 'not_found');

    expect(Flow::query()->sole()->status->value)->toBe('paused');
});

/*
| Media upload link, and the workspace's plan
*/
it('gives a link to the hosted upload page, not to the app', function () {
    // What the link does and who it lets in is in LinkAndInboxToolsTest.
    $this->tool(CreateMediaUploadLink::class)
        ->assertOk()
        ->assertStructuredContentPath('requires_sign_in', false)
        ->assertStructuredContentPath('max_files', 10)
        ->assertStructuredContentPath('next', 'get_media_upload_link')
        ->assertStructuredContentMissingPath('uploaded_after');

    ($this->as)(TeamRole::Viewer);
    $this->tool(CreateMediaUploadLink::class)->assertHasErrors()->assertStructuredContentPath('code', 'role_forbidden');

    $this->actingThroughMcp($this->user, $this->team, [Scopes::MEDIA_READ]);
    $this->tool(CreateMediaUploadLink::class)->assertHasErrors()->assertStructuredContentPath('code', 'insufficient_scope');
});

it('shows what is counted under usage and the insights history as a property of the plan', function () {
    $this->tool(GetWorkspace::class)
        ->assertOk()
        ->assertStructuredContentPath('plan.insights_history_days', 365)
        ->assertStructuredContentStructure(['usage' => ['channels', 'posts_per_month', 'api_calls_per_month']])
        ->assertStructuredContentMissingPath('usage.insights_history_days');
});
