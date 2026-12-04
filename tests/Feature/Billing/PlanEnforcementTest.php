<?php

use App\Actions\Billing\AssignPlan;
use App\Actions\Channels\SetChannelPaused;
use App\Actions\Posts\UnschedulePost;
use App\Billing\Subscriptions;
use App\Entitlements\Entitlements;
use App\Entitlements\Events\PlanLimitsApplied;
use App\Entitlements\Limit;
use App\Entitlements\PlanEnforcement;
use App\Enums\ChannelStatus;
use App\Enums\HoldReason;
use App\Enums\PostStatus;
use App\Enums\PostTargetStatus;
use App\Enums\SubscriptionStatus;
use App\Enums\TeamRole;
use App\Exceptions\PlanLimitReached;
use App\Flows\FlowStatus;
use App\Models\Channel;
use App\Models\Flow;
use App\Models\Plan;
use App\Models\Post;
use App\Models\PostTarget;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Notification;
use Tests\Feature\Posts\Support\BuildsPosts;

uses(BuildsPosts::class);

/*
|--------------------------------------------------------------------------
| A plan ended or was downgraded: what happens to what is over
|--------------------------------------------------------------------------
|
| One rule each (App\Entitlements\PlanEnforcement). Nothing is deleted and
| nothing is failed.
|
*/

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2026-11-18 09:00:00', 'UTC'));
    Notification::fake();

    [$this->user, $this->team] = $this->workspace();
    $this->fakePlatform();
    $this->fakeMedia();

    // A roomy plan to start from; each test downgrades from here.
    $this->plan = fn (array $entitlements = []) => $this->planFor($this->team, [
        'channels.max' => 10, 'members.max' => 10, 'posts.monthly' => 100, 'flows.active' => 10, 'connectors.allowed' => '*',
        ...$entitlements,
    ]);
    ($this->plan)();

    // Channels connected a minute apart, oldest first.
    $this->channels = function (int $count): array {
        $channels = [];

        foreach (range(1, $count) as $number) {
            $channels[] = $this->fakeChannel($this->team, ['name' => "Channel {$number}"]);
            $this->travel(1)->minutes();
        }

        return $channels;
    };

    $this->statuses = fn (array $channels): array => array_map(fn (Channel $channel) => $channel->fresh()->status->value, $channels);

    $this->flow = function (string $name): Flow {
        $flow = Flow::query()->create([
            'team_id' => $this->team->id, 'name' => $name, 'trigger_type' => 'post_published',
            'trigger_config' => [], 'actions' => [['type' => 'notify', 'config' => []]], 'created_by' => $this->user->id,
        ]);
        $flow->forceFill(['status' => FlowStatus::Active])->save();
        $this->travel(1)->minutes();

        return $flow;
    };

    $this->enforcement = fn (): PlanEnforcement => app(PlanEnforcement::class);
});

/*
| Channels: the ones connected first stay, the newest over the limit are paused
*/
it('pauses the newest channels over the limit and holds their posts', function () {
    Event::fake([PlanLimitsApplied::class]);

    [$first, $second, $third, $fourth] = ($this->channels)(4);
    $post = $this->scheduled($this->user, $this->team, [$first, $fourth], '+2 hours');

    ($this->plan)(['channels.max' => 2]);

    expect(($this->statuses)([$first, $second, $third, $fourth]))->toBe(['active', 'active', 'paused', 'paused'])
        ->and($third->fresh()->status_reason)->toBe(PlanEnforcement::CHANNEL_PAUSE_REASON)
        ->and($fourth->fresh()->status_reason)->toBe('plan_limit')
        // Nothing is disconnected or deleted.
        ->and(Channel::query()->where('team_id', $this->team->id)->connected()->count())->toBe(4);

    // The post for the paused channel waits; the one for a kept channel is untouched.
    $held = $this->target($post, $fourth);

    expect($held->status)->toBe(PostTargetStatus::Scheduled)
        ->and($held->hold_reason)->toBe(HoldReason::ChannelOverPlan)
        ->and($held->due_at)->toBeNull()
        ->and($held->error_code)->toBeNull()
        ->and($this->target($post, $first)->hold_reason)->toBeNull()
        ->and($post->fresh()->status)->toBe(PostStatus::Scheduled);

    $shown = collect($this->actingAs($this->user)->getJson("/app/posts/{$post->id}")->assertOk()->json('post.targets'))
        ->firstWhere('channel_id', $fourth->id);

    expect($shown['held'])->toBeTrue()
        ->and($shown['hold']['reason'])->toBe('channel_over_plan')
        ->and($shown['hold']['message'])->toBe('Channel 4 is paused because this workspace has more channels than its plan includes. This post will go out when the channel is resumed or the plan is upgraded.');

    // The hook for telling the owner, and the audit trail.
    Event::assertDispatched(PlanLimitsApplied::class, fn (PlanLimitsApplied $event) => $event->teamId === $this->team->id
        && $event->result->channelsPaused === [$third->id, $fourth->id]);

    expect(auditEntry('plan.limits_applied')->changes['channels_paused'])->toBe([$third->id, $fourth->id]);
});

it('does not publish to a channel that is paused for the plan', function () {
    [$first, $second] = ($this->channels)(2);
    $post = $this->scheduled($this->user, $this->team, [$second]);

    ($this->plan)(['channels.max' => 1]);

    $this->travel(2)->hours();
    $this->artisan('posts:dispatch')->assertSuccessful();

    expect($this->fake->calls)->toBe([])
        ->and($this->target($post)->status)->toBe(PostTargetStatus::Scheduled)
        ->and($this->target($post)->hold_reason)->toBe(HoldReason::ChannelOverPlan);
});

it('holds a post that is scheduled for a channel paused for the plan', function () {
    [$first, $second] = ($this->channels)(2);
    ($this->plan)(['channels.max' => 1]);

    $post = $this->scheduled($this->user, $this->team, [$second->fresh()]);

    expect($this->target($post)->hold_reason)->toBe(HoldReason::ChannelOverPlan);
});

it('lets the owner choose which channels to keep', function () {
    [$first, $second, $third] = ($this->channels)(3);
    $post = $this->scheduled($this->user, $this->team, [$third], '+2 hours');

    ($this->plan)(['channels.max' => 2]);
    expect(($this->statuses)([$first, $second, $third]))->toBe(['active', 'active', 'paused']);

    // Every place is taken: the paused one cannot simply be resumed.
    expect(fn () => app(SetChannelPaused::class)->handle($third->fresh(), false))->toThrow(PlanLimitReached::class);

    $this->actingAs($this->user)
        ->post("/app/channels/{$third->id}/resume")
        ->assertSessionHasErrors('entitlement');

    expect($third->fresh()->status)->toBe(ChannelStatus::Paused);

    // Make room by pausing one that was kept, then resume the one that is wanted.
    expect(app(SetChannelPaused::class)->handle($first->fresh(), true))->toBeTrue()
        ->and(app(SetChannelPaused::class)->handle($third->fresh(), false))->toBeTrue()
        ->and(($this->statuses)([$first, $second, $third]))->toBe(['paused', 'active', 'active'])
        ->and($third->fresh()->status_reason)->toBeNull()
        // Its post is scheduled again, at its own time.
        ->and($this->target($post)->hold_reason)->toBeNull()
        ->and($this->target($post)->due_at->toIso8601String())->toBe($this->target($post)->scheduled_at->toIso8601String());

    // The one paused by hand now waits its turn like any other.
    expect(fn () => app(SetChannelPaused::class)->handle($first->fresh(), false))->toThrow(PlanLimitReached::class);

    // And the choice stands: running the rule again changes nothing.
    expect(($this->enforcement)()->apply($this->team)->changed())->toBeFalse()
        ->and(($this->statuses)([$first, $second, $third]))->toBe(['paused', 'active', 'active']);
});

it('resumes the channels paused for the plan when the plan has room again, oldest first', function () {
    [$first, $second, $third, $fourth] = ($this->channels)(4);

    // One is paused by a person before anything happens.
    app(SetChannelPaused::class)->handle($second, true);

    $post = $this->scheduled($this->user, $this->team, [$fourth], '+2 hours');

    ($this->plan)(['channels.max' => 1]);
    expect(($this->statuses)([$first, $second, $third, $fourth]))->toBe(['active', 'paused', 'paused', 'paused'])
        ->and($second->fresh()->status_reason)->toBeNull();

    // Room for one more: the oldest of the ones paused for the plan comes back.
    ($this->plan)(['channels.max' => 2]);
    expect(($this->statuses)([$first, $second, $third, $fourth]))->toBe(['active', 'paused', 'active', 'paused'])
        ->and($this->target($post)->hold_reason)->toBe(HoldReason::ChannelOverPlan);

    // Room for all: the rest come back and their posts are released. The hand-paused one stays paused.
    ($this->plan)(['channels.max' => 10]);

    expect(($this->statuses)([$first, $second, $third, $fourth]))->toBe(['active', 'paused', 'active', 'active'])
        ->and($this->target($post)->hold_reason)->toBeNull()
        ->and($this->target($post)->due_at)->not->toBeNull();
});

it('pauses nothing for a limit that nobody defines', function () {
    [$first, $second] = ($this->channels)(2);

    // A plan that says nothing about channels, nor does the default plan behind it:
    // no new ones can be added, the existing ones stay.
    Plan::default()?->forceFill(['entitlements' => ['connectors.allowed' => '*']])->save();
    $plan = Plan::factory()->create();
    $plan->forceFill(['entitlements' => ['connectors.allowed' => '*']])->save();

    app(AssignPlan::class)->handle($this->team, $plan);
    app(Entitlements::class)->flush();

    expect(app(Entitlements::class)->for($this->team)->limit(Limit::Channels))->toBe(0)
        ->and(($this->enforcement)()->apply($this->team)->changed())->toBeFalse();

    expect(($this->statuses)([$first, $second]))->toBe(['active', 'active']);
});

/*
| Flows: the ones created first stay on, the newest over the limit are switched off
*/
it('switches off the newest active flows over the limit and leaves them off after an upgrade', function () {
    $first = ($this->flow)('First');
    $second = ($this->flow)('Second');
    $third = ($this->flow)('Third');

    ($this->plan)(['flows.active' => 1]);

    expect($first->fresh()->status)->toBe(FlowStatus::Active)
        ->and($second->fresh()->status)->toBe(FlowStatus::Paused)
        ->and($third->fresh()->status)->toBe(FlowStatus::Paused)
        ->and($third->fresh()->paused_reason)->toBe(PlanEnforcement::FLOW_PAUSE_REASON)
        ->and(Flow::query()->where('team_id', $this->team->id)->count())->toBe(3)
        ->and(($this->enforcement)()->standing($this->team)['flows'])->toBe(['allowed' => 1, 'switched_off' => 2]);

    // An automation never starts again by itself.
    ($this->plan)(['flows.active' => 10]);

    expect($second->fresh()->status)->toBe(FlowStatus::Paused)->and($third->fresh()->status)->toBe(FlowStatus::Paused);
});

/*
| Members: everyone keeps access, nobody new comes in
*/
it('keeps every member and refuses new ones while the workspace is over its limit', function () {
    $editor = $this->member($this->team, TeamRole::Editor);
    $viewer = $this->member($this->team, TeamRole::Viewer);

    ($this->plan)(['members.max' => 1]);

    $plan = app(Entitlements::class)->for($this->team);

    expect($this->team->memberships()->count())->toBe(3)
        ->and($editor->fresh()->belongsToTeam($this->team))->toBeTrue()
        ->and($viewer->fresh()->belongsToTeam($this->team))->toBeTrue()
        ->and(fn () => $plan->ensure(Limit::Members))->toThrow(PlanLimitReached::class)
        ->and(($this->enforcement)()->standing($this->team)['members'])->toBe(['allowed' => 1, 'used' => 3, 'over' => 2]);
});

/*
| Posts: beyond the month's allowance they are held, in the order of their time
*/
it('holds the scheduled posts beyond the monthly allowance and counts what went out first', function () {
    [$channel] = ($this->channels)(1);

    $published = $this->scheduled($this->user, $this->team, [$channel], '+1 hour');
    $second = $this->scheduled($this->user, $this->team, [$channel], '+2 hours');
    $third = $this->scheduled($this->user, $this->team, [$channel], '+3 hours');
    $fourth = $this->scheduled($this->user, $this->team, [$channel], '+4 hours');

    $this->makeDue($published);
    $this->tick();
    expect($this->target($published)->status)->toBe(PostTargetStatus::Published);

    // Down to two posts a month: one is used, one scheduled post still fits.
    ($this->plan)(['posts.monthly' => 2]);

    expect($this->target($second)->hold_reason)->toBeNull();

    foreach ([$third, $fourth] as $post) {
        $target = $this->target($post);

        expect($target->status)->toBe(PostTargetStatus::Scheduled)
            ->and($target->hold_reason)->toBe(HoldReason::PlanPostLimit)
            ->and($target->due_at)->toBeNull()
            ->and($target->scheduled_at)->not->toBeNull()
            ->and($target->error_code)->toBeNull()
            ->and($post->fresh()->status)->toBe(PostStatus::Scheduled);
    }

    // Not deleted, and their place in the month is kept.
    expect(Post::query()->where('team_id', $this->team->id)->count())->toBe(4)
        ->and($this->postsUsed($this->team))->toBe(4)
        ->and(($this->enforcement)()->standing($this->team)['posts'])->toBe(['allowed' => 2, 'held' => 2]);

    $this->actingAs($this->user)->getJson("/app/posts/{$third->id}")
        ->assertJsonPath('post.targets.0.hold.reason', 'plan_post_limit')
        ->assertJsonPath('post.targets.0.hold.until', null);

    // Their time comes: the one that fits goes out, the held ones stay put.
    $this->travel(5)->hours();
    $this->artisan('posts:dispatch')->assertSuccessful();

    expect($this->target($second)->status)->toBe(PostTargetStatus::Published)
        ->and($this->target($third)->hold_reason)->toBe(HoldReason::PlanPostLimit)
        ->and($this->target($fourth)->hold_reason)->toBe(HoldReason::PlanPostLimit)
        ->and($this->fake->count('publish'))->toBe(2);

    // The plan has room again: they go out now, their time having passed.
    ($this->plan)(['posts.monthly' => 100]);

    expect($this->target($third)->hold_reason)->toBeNull()
        ->and($this->target($third)->due_at->toIso8601String())->toBe(now()->toIso8601String());

    $this->artisan('posts:dispatch')->assertSuccessful();

    expect($this->target($third)->status)->toBe(PostTargetStatus::Published)
        ->and($this->target($fourth)->status)->toBe(PostTargetStatus::Published);
});

it('releases a held post when an earlier one of its month goes back to draft', function () {
    [$channel] = ($this->channels)(1);

    $first = $this->scheduled($this->user, $this->team, [$channel], '+1 hour');
    $second = $this->scheduled($this->user, $this->team, [$channel], '+2 hours');
    $third = $this->scheduled($this->user, $this->team, [$channel], '+3 hours');

    ($this->plan)(['posts.monthly' => 2]);
    expect($this->target($third)->hold_reason)->toBe(HoldReason::PlanPostLimit);

    app(UnschedulePost::class)->handle($this->user, $first->fresh());

    // The dispatcher looks every minute.
    $this->artisan('posts:dispatch')->assertSuccessful();

    $target = $this->target($third);

    expect($target->hold_reason)->toBeNull()
        // Its own time is still ahead: it keeps it.
        ->and($target->due_at->toIso8601String())->toBe($target->scheduled_at->toIso8601String())
        ->and($this->target($second)->hold_reason)->toBeNull();
});

it('stops a post over the allowance at the last moment, when nothing held it before', function () {
    [$channel] = ($this->channels)(1);

    $earlier = $this->scheduled($this->user, $this->team, [$channel], '+1 hour');
    $later = $this->scheduled($this->user, $this->team, [$channel], '+2 hours');

    // An admin lowers the limit for this workspace. Nothing has looked at its posts yet.
    $this->team->forceFill(['limit_overrides' => ['posts.monthly' => ['value' => 1]]])->save();

    PostTarget::query()->where('post_id', $earlier->id)->update(['scheduled_at' => now()->subMinutes(2), 'due_at' => now()->subMinutes(2)]);
    PostTarget::query()->where('post_id', $later->id)->update(['scheduled_at' => now()->subMinute(), 'due_at' => now()->subMinute()]);

    expect($this->tick())->toBe(2);

    $held = $this->target($later);

    expect($this->target($earlier)->status)->toBe(PostTargetStatus::Published)
        ->and($held->status)->toBe(PostTargetStatus::Scheduled)
        ->and($held->hold_reason)->toBe(HoldReason::PlanPostLimit)
        ->and($held->attempts)->toBe(0)
        ->and($this->fake->count('publish'))->toBe(1);
});

it('moves a post from waiting for the plan to waiting for its channel when that is paused too', function () {
    [$channel] = ($this->channels)(1);

    $first = $this->scheduled($this->user, $this->team, [$channel], '+1 hour');
    $second = $this->scheduled($this->user, $this->team, [$channel], '+2 hours');

    ($this->plan)(['posts.monthly' => 1]);
    expect($this->target($second)->hold_reason)->toBe(HoldReason::PlanPostLimit);

    app(SetChannelPaused::class)->handle($channel->fresh(), true);
    ($this->plan)(['posts.monthly' => 100]);

    expect($this->target($second)->hold_reason)->toBe(HoldReason::ChannelPaused)
        ->and($this->target($second)->due_at)->toBeNull();
});

/*
| When it runs
*/
it('brings the workspace in line when its plan ends', function () {
    // The default plan (seeded by a migration) is where a workspace goes when its plan ends.
    $free = Plan::default();
    expect($free)->not->toBeNull();
    $free->forceFill(['key' => 'free', 'entitlements' => [...$free->entitlements, 'channels.max' => 1, 'flows.active' => 0, 'posts.monthly' => 100]])->save();
    $pro = Plan::factory()->withEntitlements(['channels.max' => 10])->create(['key' => 'pro', 'name' => 'Pro']);
    app(Entitlements::class)->flush();

    // A plan given until tomorrow.
    app(Subscriptions::class)->grant($this->team, $pro, now()->addDay());

    [$first, $second] = ($this->channels)(2);
    $flow = ($this->flow)('Welcome');

    expect(($this->statuses)([$first, $second]))->toBe(['active', 'active']);

    $this->travel(2)->days();
    $this->artisan('billing:run')->assertSuccessful();

    $subscription = $this->team->subscriptions()->live()->with('plan')->sole();

    expect($subscription->plan->key)->toBe('free')
        ->and($subscription->status)->toBe(SubscriptionStatus::Active)
        ->and(($this->statuses)([$first, $second]))->toBe(['active', 'paused'])
        ->and($second->fresh()->status_reason)->toBe('plan_limit')
        ->and($flow->fresh()->status)->toBe(FlowStatus::Paused);
});

it('catches what has no event of its own in the hourly sweep', function () {
    [$first, $second] = ($this->channels)(2);

    // An admin's override lowers the limit; no plan changed.
    $this->team->forceFill(['limit_overrides' => ['channels.max' => ['value' => 1]]])->save();
    expect(($this->statuses)([$first, $second]))->toBe(['active', 'active']);

    $this->artisan('billing:run')->assertSuccessful();
    expect(($this->statuses)([$first, $second]))->toBe(['active', 'paused']);

    // Not again within the hour, whatever happens.
    app(SetChannelPaused::class)->handle($first->fresh(), true);
    app(SetChannelPaused::class)->handle($second->fresh(), false);
    $this->team->forceFill(['limit_overrides' => ['channels.max' => ['value' => 0]]])->save();

    $this->artisan('billing:run')->assertSuccessful();
    expect($second->fresh()->status)->toBe(ChannelStatus::Active);

    $this->travel(56)->minutes();
    $this->artisan('billing:run')->assertSuccessful();
    expect($second->fresh()->status)->toBe(ChannelStatus::Paused);
});

it('changes nothing in a workspace that is within its plan', function () {
    Event::fake([PlanLimitsApplied::class]);

    [$first, $second] = ($this->channels)(2);
    ($this->flow)('Welcome');
    $this->scheduled($this->user, $this->team, [$first]);

    $result = ($this->enforcement)()->apply($this->team);

    expect($result->changed())->toBeFalse()
        ->and($result->toArray())->toBe(['channels_paused' => [], 'channels_resumed' => [], 'flows_switched_off' => [], 'posts_held' => 0, 'posts_released' => 0])
        ->and(auditEntry('plan.limits_applied'))->toBeNull()
        ->and(($this->enforcement)()->standing($this->team))->toBe([
            'channels' => ['allowed' => 10, 'paused' => 0],
            'flows' => ['allowed' => 10, 'switched_off' => 0],
            'members' => ['allowed' => 10, 'used' => 1, 'over' => 0],
            'posts' => ['allowed' => 100, 'held' => 0],
        ]);

    Event::assertNotDispatched(PlanLimitsApplied::class);
});

it('has no restricted state: a subscription is live or ended', function () {
    expect(SubscriptionStatus::tryFrom('restricted'))->toBeNull()
        ->and(array_map(fn (SubscriptionStatus $status) => $status->value, SubscriptionStatus::cases()))
        ->toBe(['trialing', 'active', 'past_due', 'canceled', 'expired']);
});
