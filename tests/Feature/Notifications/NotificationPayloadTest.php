<?php

use App\Actions\Flows\ReassignFlowActors;
use App\Entitlements\Entitlements;
use App\Entitlements\Limit;
use App\Enums\TeamRole;
use App\Models\Subscription;
use App\Models\WebhookEndpoint;
use App\Notifications\Billing\PaymentFailedNotification;
use App\Notifications\Billing\SubscriptionCancelledNotification;
use App\Notifications\Billing\TrialEndingNotification;
use App\Notifications\Billing\UsageNearLimitNotification;
use App\Notifications\Channels\ChannelReconnectNotification;
use App\Notifications\Flows\FlowMessageNotification;
use App\Notifications\Flows\FlowPausedNotification;
use App\Notifications\Flows\FlowsReassignedNotification;
use App\Notifications\NotificationKind;
use App\Notifications\Posts\BatchFinishedNotification;
use App\Notifications\Posts\PostFailedNotification;
use App\Notifications\Posts\PostHeldNotification;
use App\Notifications\Webhooks\WebhookEndpointFailingNotification;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Notification;
use Tests\Feature\Flows\Support\BuildsFlows;

uses(BuildsFlows::class);

beforeEach(function () {
    $this->withoutVite();
    $this->travelTo(CarbonImmutable::parse('2026-11-18 02:00:00', 'UTC'));
    [$this->user, $this->team] = $this->workspace();
    $this->commentingPlatform();
    $this->fakeMedia();
    $this->planFor($this->team, ['posts.monthly' => 5000, 'connectors.allowed' => '*', 'channels.max' => 10, 'flows.active' => 5]);
    $this->channel = $this->fakeChannel($this->team, ['name' => 'Ada on X', 'handle' => '@ada']);
    $this->slug = $this->team->slug;
});

/*
| One shape for the panel
*/
it('gives every notification the same payload: kind, title, body, url, team_id', function () {
    $post = $this->scheduled($this->user, $this->team, [$this->channel]);
    $target = $this->target($post);
    $flow = $this->flow($this->user, $this->team, ['type' => 'post_published', 'config' => []], [['type' => 'add_first_comment', 'config' => ['text' => 'Hi']]], enable: false, name: 'Welcome');
    $endpoint = WebhookEndpoint::factory()->create(['team_id' => $this->team->id]);
    // The plan given in beforeEach is the workspace's one subscription.
    $subscription = app(Entitlements::class)->for($this->team)->subscription();
    expect($subscription)->toBeInstanceOf(Subscription::class);
    $subscription->forceFill(['trial_ends_at' => now()->addDays(3), 'current_period_end' => now()->addMonth()])->save();

    $expected = [
        'post_failed' => [new PostFailedNotification($post, $target), "/app/posts/{$post->id}/edit"],
        'post_held' => [new PostHeldNotification($post, $target), '/app/channels'],
        'channel_reconnect' => [new ChannelReconnectNotification($this->channel), '/app/channels'],
        'flow_paused' => [new FlowPausedNotification($flow), "/app/flows?flow={$flow->id}"],
        'flow_reassigned' => [new FlowsReassignedNotification($this->team, ['Welcome'], 'Grace'), '/app/flows'],
        'flow_message' => [new FlowMessageNotification($flow, 'A post went out', ['database'], 'A post was published.', $post->id), "/app/posts/{$post->id}/edit"],
        'webhook_failing' => [new WebhookEndpointFailingNotification($endpoint, false), "/settings/workspaces/{$this->slug}/webhooks"],
        'webhook_disabled' => [new WebhookEndpointFailingNotification($endpoint, true), "/settings/workspaces/{$this->slug}/webhooks"],
        'usage_limit_near' => [new UsageNearLimitNotification($this->team, Limit::PostsMonthly, 8, 10, '2026-12-01'), "/settings/workspaces/{$this->slug}/billing"],
        'billing_payment_failed' => [new PaymentFailedNotification($subscription), "/settings/workspaces/{$this->slug}/billing"],
        'billing_subscription_cancelled' => [new SubscriptionCancelledNotification($subscription, SubscriptionCancelledNotification::SCHEDULED), "/settings/workspaces/{$this->slug}/billing"],
        'billing_trial_ending' => [new TrialEndingNotification($subscription), "/settings/workspaces/{$this->slug}/billing"],
    ];

    foreach ($expected as $kind => [$notification, $path]) {
        $data = $notification->toArray($this->user);

        expect(array_slice(array_keys($data), 0, 5))->toBe(['kind', 'title', 'body', 'url', 'team_id'], $kind)
            ->and($data['kind'])->toBe($kind)
            ->and(NotificationKind::tryFrom($data['kind']))->not->toBeNull()
            ->and($data['title'])->toBeString()->not->toBe('')
            ->and($data['body'])->toBeString()->not->toBe('')
            ->and(str_contains($data['url'], $path))->toBeTrue($kind)
            // A page of the app names its workspace, so the link opens in it.
            ->and(! str_starts_with($path, '/app/') || str_contains($data['url'], "workspace={$this->slug}"))->toBeTrue($kind)
            ->and($data['team_id'])->toBe($this->team->id, $kind);
    }
});

it('says it in plain sentences', function () {
    $post = $this->scheduled($this->user, $this->team, [$this->channel]);
    $target = $this->target($post);
    $target->forceFill(['error_message' => 'X refused the request (HTTP 403): too long.'])->save();

    expect((new PostFailedNotification($post, $target))->toArray($this->user))
        ->toMatchArray(['title' => 'Your post to Ada on X did not go out', 'body' => 'X refused the request (HTTP 403): too long.'])
        ->and((new ChannelReconnectNotification($this->channel))->toArray($this->user))
        ->toMatchArray(['title' => 'Ada on X needs to be reconnected', 'body' => 'Posts scheduled for this channel wait until it is reconnected. Nothing is lost.'])
        ->and((new UsageNearLimitNotification($this->team, Limit::PostsMonthly, 850, 1000, '2026-12-01'))->toArray($this->user))
        ->toMatchArray([
            'title' => "{$this->team->name} has used 85% of its posts per month",
            'body' => '850 of 1,000 posts per month are used. The count starts again on 1 December 2026.',
            'limit' => 'posts_per_month',
        ])
        ->and((new FlowsReassignedNotification($this->team, ['Welcome', 'Digest'], 'Grace'))->toArray($this->user))
        ->toMatchArray(['title' => '2 flows now act as you', 'body' => "Grace left {$this->team->name} or can no longer manage flows, so they were handed to you.", 'flows' => 2]);
});

it('leaves the emails as they were', function () {
    $post = $this->scheduled($this->user, $this->team, [$this->channel]);
    $mail = (new PostFailedNotification($post, $this->target($post)))->toMail($this->user);

    expect($mail->subject)->toBe('Your post to Ada on X did not go out')
        ->and($mail->actionText)->toBe('Open the post')
        ->and($mail->actionUrl)->toContain("/app/plan?post={$post->id}");
});

/*
| Sent where the thing happens
*/
it('tells the owner, the admins and whoever connected a channel that it needs reconnecting, once', function () {
    $admin = $this->member($this->team, TeamRole::Admin);
    $connector = $this->member($this->team, TeamRole::Editor);
    $editor = $this->member($this->team, TeamRole::Editor);
    $this->channel->forceFill(['connected_by' => $connector->id])->save();

    $this->channel->markReconnectRequired('token_revoked', 'X no longer accepts this connection.');

    foreach ([$this->user, $admin, $connector] as $person) {
        $row = $person->notifications()->sole();

        expect($row->type)->toBe(ChannelReconnectNotification::class)
            ->and($row->data)->toMatchArray([
                'kind' => 'channel_reconnect',
                'title' => 'Ada on X needs to be reconnected',
                'team_id' => $this->team->id,
                'channel_id' => $this->channel->id,
                'reason' => 'token_revoked',
            ]);
    }

    expect($editor->notifications()->count())->toBe(0);

    // Found again while it is still broken: nothing more is said.
    $this->channel->fresh()->markReconnectRequired('token_revoked');

    expect($this->user->notifications()->count())->toBe(1);
});

it('does not tell an author twice whose posts were put on hold for that channel', function () {
    $admin = $this->member($this->team, TeamRole::Admin);
    $this->scheduled($this->user, $this->team, [$this->channel], '+3 hours');

    $this->channel->markReconnectRequired('token_revoked');

    expect($this->user->notifications()->sole()->type)->toBe(PostHeldNotification::class)
        ->and($admin->notifications()->sole()->type)->toBe(ChannelReconnectNotification::class);
});

it('tells the owner when flows are handed to them', function () {
    $leaver = $this->member($this->team, TeamRole::Admin);
    $leaver->forceFill(['name' => 'Grace Hopper'])->save();

    $this->flow($leaver, $this->team, ['type' => 'post_published', 'config' => []], [['type' => 'add_first_comment', 'config' => ['text' => 'Hi']]], enable: false, name: 'Welcome');
    $this->flow($leaver, $this->team, ['type' => 'post_published', 'config' => []], [['type' => 'add_first_comment', 'config' => ['text' => 'Hi']]], enable: false, name: 'Digest');

    $this->team->memberships()->where('user_id', $leaver->id)->delete();

    expect(app(ReassignFlowActors::class)->handle())->toBe(2);

    $row = $this->user->notifications()->sole();

    expect($row->type)->toBe(FlowsReassignedNotification::class)
        ->and($row->data)->toMatchArray([
            'kind' => 'flow_reassigned',
            'title' => '2 flows now act as you',
            'team_id' => $this->team->id,
            'flows' => 2,
            'from' => 'Grace Hopper',
        ])
        ->and($row->data['flow_names'])->toEqualCanonicalizing(['Welcome', 'Digest'])
        ->and($leaver->notifications()->count())->toBe(0);

    // Nothing left to hand over, nothing more to say.
    app(ReassignFlowActors::class)->handle();

    expect($this->user->notifications()->count())->toBe(1);
});

it('tells whoever scheduled a batch when it is done, in the app', function () {
    Notification::fake();

    $this->actingAs($this->user);

    $batch = $this->postJson('/app/batches', ['csv' => implode("\n", [
        'text,date,time,channels',
        'First,2026-12-01,09:00,@ada',
        'Second,2026-12-02,21:15,@ada',
        'Broken,soon,09:00,@ada',
    ])])->assertCreated()->json('batch.id');

    $this->postJson("/app/batches/{$batch}/schedule")->assertStatus(202);

    Notification::assertSentToTimes($this->user, BatchFinishedNotification::class, 1);
    Notification::assertSentTo($this->user, BatchFinishedNotification::class, function (BatchFinishedNotification $notification, array $channels) use ($batch) {
        $data = $notification->toArray($this->user);

        expect($channels)->toBe(['database'])
            ->and($data)->toMatchArray([
                'kind' => 'batch_finished',
                'title' => 'Your batch finished scheduling',
                'body' => '2 rows became scheduled posts. 1 row needs fixing before it can be scheduled.',
                'team_id' => $this->team->id,
                'batch_id' => $batch,
            ])
            ->and($data['url'])->toContain("/app/batches/{$batch}/edit?workspace=");

        return true;
    });
});
