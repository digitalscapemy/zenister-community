<?php

use App\Actions\Engine\TargetHolds;
use App\Actions\Inbox\QueueInboxSyncs;
use App\Actions\Inbox\SyncInbox;
use App\Actions\Insights\RequestInsightsSync;
use App\Actions\Insights\SyncChannelInsights;
use App\Connectors\Inbox\InboxKind;
use App\Connectors\Runtime\ConnectorRegistry;
use App\Entitlements\Feature;
use App\Entitlements\TeamEntitlements;
use App\Enums\HoldReason;
use App\Enums\PostStatus;
use App\Enums\PostTargetStatus;
use App\Insights\MetricsSources;
use App\Jobs\Inbox\SyncInboxJob;
use App\Jobs\Insights\SyncChannelInsightsJob;
use App\Models\InboxSyncState;
use App\Models\InsightsSyncState;
use App\Notifications\Posts\PostHeldNotification;
use App\Posts\PostValidator;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Tests\Feature\Inbox\Support\UsesInbox;
use Tests\Feature\Insights\SeedsInsights;
use Tests\Feature\Posts\Support\BuildsPosts;

uses(BuildsPosts::class, UsesInbox::class, SeedsInsights::class);

/*
| A plan's connector list is checked when a channel is connected. A plan
| can change afterwards (a downgrade, a plan edited in /admin): the channel
| stays connected, its posts are held instead of sent, and its inbox and
| numbers are left alone until the plan offers the platform again.
*/
beforeEach(function () {
    $this->freezeSecond();
    [$this->user, $this->team] = $this->workspace();
    $this->fakePlatform();
    $this->fakeMedia();
    $this->channel = $this->fakeChannel($this->team, ['name' => 'Ada on X']);
    config(['publishing.jitter' => 0]);

    // Put the workspace on a plan that offers these platforms, as a plan change does.
    $this->offer = function (array|string $connectors, array $more = []) {
        $this->planFor($this->team, [TeamEntitlements::CONNECTORS => $connectors, ...$more]);
        app()->forgetScopedInstances();
        $this->team->refresh();
    };
});

it('holds a post instead of sending it when the plan does not offer the platform', function () {
    Notification::fake();

    ($this->offer)('*');
    $post = $this->scheduled($this->user, $this->team, [$this->channel]);
    $this->makeDue($post);

    // The workspace moves to a plan without X.
    ($this->offer)(['facebook', 'instagram']);

    expect($this->tick())->toBe(1);

    $target = $this->target($post);

    expect($this->fake->calls)->toBe([])
        ->and($target->status)->toBe(PostTargetStatus::Scheduled)
        ->and($target->isHeld())->toBeTrue()
        ->and($target->hold_reason)->toBe(HoldReason::ConnectorNotInPlan)
        ->and($target->due_at)->toBeNull()
        ->and($target->attempts)->toBe(0)
        ->and($target->error_class)->toBeNull()
        ->and($post->fresh()->status)->toBe(PostStatus::Scheduled);

    // Its time comes and goes: nothing is claimed, nothing fails, nobody is mailed.
    $this->travel(3)->hours();
    $this->artisan('posts:dispatch')->assertSuccessful();

    expect($this->target($post)->hold_reason)->toBe(HoldReason::ConnectorNotInPlan)->and($this->fake->calls)->toBe([]);
    Notification::assertNotSentTo($this->user, PostHeldNotification::class);
});

it('says so on the post, with the reason the screen links to the plans for', function () {
    ($this->offer)('*');
    $post = $this->scheduled($this->user, $this->team, [$this->channel]);
    $this->makeDue($post);
    ($this->offer)(['facebook']);
    $this->tick();

    $shown = $this->actingAs($this->user)->getJson("/app/posts/{$post->id}")->assertOk();

    $shown->assertJsonPath('post.held', true)
        ->assertJsonPath('post.targets.0.held', true)
        ->assertJsonPath('post.targets.0.hold.reason', 'connector_not_in_plan')
        ->assertJsonPath('post.targets.0.hold.message', "X is not part of this workspace's plan. This post will go out once the plan includes it.")
        ->assertJsonPath('post.targets.0.hold.until', null)
        ->assertJsonPath('post.targets.0.error', null);

    // The composer's check warns before the time comes; it does not stop a draft from being scheduled.
    $issue = collect($shown->json('validation.issues'))->firstWhere('code', 'connector_not_in_plan');

    expect($issue)->toMatchArray(['severity' => 'warning', 'field' => 'channel', 'channel_id' => $this->channel->id])
        ->and($shown->json('validation.valid'))->toBeTrue();
});

it('lets the post go once the plan offers the platform again', function () {
    ($this->offer)('*');
    $post = $this->scheduled($this->user, $this->team, [$this->channel]);
    $this->makeDue($post);
    ($this->offer)(['facebook']);
    $this->tick();

    expect($this->target($post)->isHeld())->toBeTrue();

    // An upgrade. No event tells the engine: the dispatcher's sweep finds it.
    ($this->offer)(['facebook', 'x']);
    $this->artisan('posts:dispatch')->assertSuccessful();

    expect($this->target($post)->status)->toBe(PostTargetStatus::Published)
        ->and($this->target($post)->hold_reason)->toBeNull()
        ->and($this->fake->calls)->toBe(['publish'])
        ->and($post->fresh()->status)->toBe(PostStatus::Published);
});

it('keeps the planned time of a post that is released before it is due', function () {
    ($this->offer)(['facebook']);
    $post = $this->scheduled($this->user, $this->team, [$this->channel], '+5 hours');
    $planned = $this->target($post)->scheduled_at;

    // Held at the moment it would go out, so nothing is held yet.
    expect($this->target($post)->isHeld())->toBeFalse();

    $this->travel(6)->hours();
    $this->tick();

    expect($this->target($post)->hold_reason)->toBe(HoldReason::ConnectorNotInPlan)
        ->and($this->target($post)->scheduled_at->equalTo($planned))->toBeTrue();

    ($this->offer)('*');

    expect(app(TargetHolds::class)->sweep())->toBe(1)
        // Its time has passed, so it is due now.
        ->and($this->target($post)->due_at->equalTo(now()))->toBeTrue();
});

it('honours an override of the workspace over its plan, both ways', function () {
    ($this->offer)(['facebook']);

    $override = function (mixed $value) {
        $this->team->forceFill(['limit_overrides' => [TeamEntitlements::CONNECTORS => ['value' => $value]]])->save();
        app()->forgetScopedInstances();
    };

    $holds = fn () => app(TargetHolds::class)->reasonFor($this->channel->fresh());

    expect($holds())->toBe(HoldReason::ConnectorNotInPlan);

    $override(['x']);
    expect($holds())->toBeNull();

    $override([]);
    expect($holds())->toBe(HoldReason::ConnectorNotInPlan);
});

it('stops nothing where no plan says which platforms a workspace has', function () {
    // No subscription and no default plan: an installation that is not set up yet.
    expect(app(ConnectorRegistry::class)->inPlan($this->team, 'x'))->toBeTrue()
        ->and(app(TargetHolds::class)->reasonFor($this->channel))->toBeNull()
        ->and(collect(app(PostValidator::class)->validate($this->draft($this->user, $this->team, [$this->channel]))->toArray()['issues'])->pluck('code')->all())
        ->not->toContain('connector_not_in_plan');

    $post = $this->scheduled($this->user, $this->team, [$this->channel]);
    $this->makeDue($post);
    $this->tick();

    expect($this->target($post)->status)->toBe(PostTargetStatus::Published);
});

it('leaves the inbox of such a channel alone, without recording a failure', function () {
    Http::preventStrayRequests();
    Queue::fake();

    ($this->offer)(['x'], [Feature::Inbox->value => true]);
    $page = $this->facebookPage($this->team);

    expect(app(QueueInboxSyncs::class)->handle($this->team, force: true))->toBe(0)
        ->and(app(SyncInbox::class)->handle($page->fresh(), InboxKind::Comment))->toBe(SyncInbox::SKIPPED)
        ->and(InboxSyncState::query()->count())->toBe(0);

    Queue::assertNotPushed(SyncInboxJob::class);
    Http::assertNothingSent();

    // Back in the plan: pulled again.
    ($this->offer)(['x', 'facebook'], [Feature::Inbox->value => true]);

    expect(app(QueueInboxSyncs::class)->handle($this->team, force: true))->toBeGreaterThan(0);
    Queue::assertPushed(SyncInboxJob::class);
});

it('leaves the numbers of such a channel alone, and keeps what it has', function () {
    Http::preventStrayRequests();
    Queue::fake();

    // Only the Page is looked at here: the X channel of the plan is out of the way.
    $this->channel->forceFill(['disconnected_at' => now()])->save();

    ($this->offer)(['x'], [Feature::Insights->value => true]);
    $page = $this->insightsChannel($this->team, 'facebook', ['kind' => 'page']);

    expect(app(MetricsSources::class)->availability($page->fresh()))->toBe(MetricsSources::NOT_IN_PLAN);

    $state = app(SyncChannelInsights::class)->handle($page->fresh());

    expect($state->exists)->toBeFalse()
        ->and(InsightsSyncState::query()->count())->toBe(0)
        ->and(app(RequestInsightsSync::class)->handle($this->team, $page->fresh()))->toBe(['queued' => 0, 'waiting' => 0]);

    $this->artisan('insights:sync')->expectsOutputToContain('Queued 0 insights sync(s).')->assertSuccessful();

    Queue::assertNotPushed(SyncChannelInsightsJob::class);
    Http::assertNothingSent();

    // Back in the plan: read again.
    ($this->offer)('*', [Feature::Insights->value => true]);

    expect(app(MetricsSources::class)->availability($page->fresh()))->toBe(MetricsSources::READY);

    $this->artisan('insights:sync')->expectsOutputToContain('Queued 1 insights sync(s).')->assertSuccessful();
});
