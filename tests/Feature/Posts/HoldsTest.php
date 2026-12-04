<?php

use App\Actions\Channels\CheckChannelHealth;
use App\Actions\Channels\DisconnectChannel;
use App\Actions\Channels\SetChannelPaused;
use App\Actions\Posts\RetryTarget;
use App\Connectors\ConnectorApps;
use App\Connectors\Exceptions\AppCredentialsError;
use App\Connectors\Exceptions\AuthExpired;
use App\Connectors\Exceptions\PermanentError;
use App\Connectors\Exceptions\TransientError;
use App\Connectors\Runtime\StepResult;
use App\Enums\ChannelStatus;
use App\Enums\HoldReason;
use App\Enums\PostStatus;
use App\Enums\PostTargetStatus;
use App\Enums\TeamRole;
use App\Exceptions\Posts\InvalidPostState;
use App\Models\Connector;
use App\Models\Post;
use App\Models\PostTarget;
use App\Notifications\Posts\PostFailedNotification;
use App\Notifications\Posts\PostHeldNotification;
use Illuminate\Support\Facades\Notification;
use Tests\Feature\Posts\Support\BuildsPosts;

uses(BuildsPosts::class);

beforeEach(function () {
    $this->freezeSecond();
    [$this->user, $this->team] = $this->workspace();
    $this->fakePlatform();
    $this->fakeMedia();
    $this->channel = $this->fakeChannel($this->team, ['name' => 'Ada on X']);
    config(['publishing.jitter' => 0]);
});

/*
| Owner decision 6: a channel that needs a reconnect HOLDS its posts.
*/
it('holds scheduled posts the moment their channel needs a reconnect', function () {
    Notification::fake();

    $post = $this->scheduled($this->user, $this->team, [$this->channel], '+3 hours');

    $this->channel->markReconnectRequired('token_revoked', 'X no longer accepts this connection.');

    $target = $this->target($post);

    expect($target->status)->toBe(PostTargetStatus::Scheduled)
        ->and($target->isHeld())->toBeTrue()
        ->and($target->hold_reason)->toBe(HoldReason::ChannelReconnectRequired)
        ->and($target->due_at)->toBeNull()
        ->and($target->scheduled_at)->not->toBeNull()
        ->and($post->fresh()->status)->toBe(PostStatus::Scheduled);

    Notification::assertSentTo($this->user, PostHeldNotification::class, 1);

    // Its time comes and goes: nothing is claimed, nothing fails.
    $this->travel(4)->hours();

    expect($this->tick())->toBe(0)->and($this->fake->calls)->toBe([])->and($this->target($post)->status)->toBe(PostTargetStatus::Scheduled);
});

it('publishes held posts once the channel is healthy again', function () {
    $post = $this->scheduled($this->user, $this->team, [$this->channel], '+1 hour');

    $this->channel->markReconnectRequired('token_revoked');
    $this->travel(2)->hours();
    $this->tick();

    // A reconnect (FinishConnect) or a passing health check sets the channel active again.
    expect(app(CheckChannelHealth::class)->handle($this->channel->fresh()))->toBeNull();

    $target = $this->target($post);

    expect($this->channel->fresh()->status)->toBe(ChannelStatus::Active)
        ->and($target->isHeld())->toBeFalse()
        ->and($target->hold_reason)->toBeNull()
        ->and($target->error_class)->toBeNull()
        // Its time has passed, so it is due now.
        ->and($target->due_at->equalTo(now()))->toBeTrue();

    expect($this->tick())->toBe(1)
        ->and($this->target($post)->status)->toBe(PostTargetStatus::Published)
        ->and($post->fresh()->status)->toBe(PostStatus::Published);
});

it('keeps the planned time of a held post that is released before it is due', function () {
    $post = $this->scheduled($this->user, $this->team, [$this->channel], '+5 hours');
    $planned = $this->target($post)->scheduled_at;

    $this->channel->markReconnectRequired('token_revoked');
    $this->channel->fresh()->forceFill(['status' => ChannelStatus::Active, 'status_reason' => null])->save();

    expect($this->target($post)->due_at->equalTo($planned))->toBeTrue()->and($this->tick())->toBe(0);
});

it('resumes a publish that was held half way, from its checkpoints', function () {
    $file = $this->media->add($this->team);
    $post = $this->scheduled($this->user, $this->team, [$this->channel], extra: ['media' => [['media_id' => $file]]]);
    $this->makeDue($post);

    $this->fake->on('publish', new AuthExpired('X no longer accepts this connection.', 'token_revoked', 401));
    $this->fake->refreshError = new AuthExpired('The refresh token was revoked.', 'token_revoked', 400);
    $this->tick();

    expect($this->target($post)->isHeld())->toBeTrue()->and($this->fake->calls)->toBe(['media:0:upload', 'publish']);

    $this->fake->refreshError = null;
    $this->channel->fresh()->forceFill(['status' => ChannelStatus::Active, 'status_reason' => null])->save();
    $this->tick();

    expect($this->target($post)->status)->toBe(PostTargetStatus::Published)
        // The upload is not done again; the refused publish step is.
        ->and($this->fake->calls)->toBe(['media:0:upload', 'publish', 'publish'])
        ->and($this->fake->reconciled)->toBe([]);
});

it('holds posts for a paused channel and lets them go when it is resumed', function () {
    Notification::fake();

    $post = $this->scheduled($this->user, $this->team, [$this->channel]);

    app(SetChannelPaused::class)->handle($this->channel, true);

    expect($this->target($post)->hold_reason)->toBe(HoldReason::ChannelPaused);

    $this->travel(2)->hours();
    expect($this->tick())->toBe(0);

    app(SetChannelPaused::class)->handle($this->channel->fresh(), false);
    $this->tick();

    expect($this->target($post)->status)->toBe(PostTargetStatus::Published);

    // Pausing is something a person did on purpose: nobody is mailed about it.
    Notification::assertNothingSent();
});

it('holds a post scheduled to a channel that is already paused', function () {
    app(SetChannelPaused::class)->handle($this->channel, true);

    $post = $this->scheduled($this->user, $this->team, [$this->channel->fresh()]);

    expect($this->target($post)->status)->toBe(PostTargetStatus::Scheduled)
        ->and($this->target($post)->hold_reason)->toBe(HoldReason::ChannelPaused)
        ->and($this->target($post)->due_at)->toBeNull();
});

it('holds posts while publishing to the platform is switched off, and the dispatcher releases them', function () {
    $post = $this->scheduled($this->user, $this->team, [$this->channel]);
    $this->makeDue($post);

    Connector::query()->where('platform', 'x')->update(['publish_enabled' => false]);
    app(ConnectorApps::class)->flush();
    app()->forgetScopedInstances();

    $this->tick();

    expect($this->target($post)->hold_reason)->toBe(HoldReason::ConnectorDisabled)->and($this->fake->calls)->toBe([]);

    Connector::query()->where('platform', 'x')->update(['publish_enabled' => true]);
    app(ConnectorApps::class)->flush();
    app()->forgetScopedInstances();

    // No event tells the engine about it: the dispatcher's sweep finds it.
    $this->artisan('posts:dispatch')->assertSuccessful();

    expect($this->target($post)->status)->toBe(PostTargetStatus::Published);
});

it('turns scheduled posts into drafts when their channel is disconnected', function () {
    $this->planFor($this->team, ['posts.monthly' => 10, 'connectors.allowed' => '*', 'channels.max' => 10]);

    $post = $this->scheduled($this->user, $this->team, [$this->channel]);
    expect($this->postsUsed($this->team))->toBe(1);

    app(DisconnectChannel::class)->handle($this->channel);

    expect($this->target($post)->status)->toBe(PostTargetStatus::Draft)
        ->and($post->fresh()->status)->toBe(PostStatus::Draft)
        ->and($this->postsUsed($this->team))->toBe(0);
});

/*
| Notifications: once per incident
*/
it('tells the author once about a channel that needs a reconnect, however many posts wait', function () {
    Notification::fake();

    $editor = $this->member($this->team, TeamRole::Editor);

    $this->scheduled($this->user, $this->team, [$this->channel], '+1 hour');
    $this->scheduled($this->user, $this->team, [$this->channel], '+2 hours');
    $this->scheduled($this->user, $this->team, [$this->channel], '+3 hours');
    $this->scheduled($editor, $this->team, [$this->channel], '+4 hours');

    $this->channel->markReconnectRequired('token_revoked');

    expect(PostTarget::query()->held()->count())->toBe(4);

    Notification::assertSentToTimes($this->user, PostHeldNotification::class, 1);
    Notification::assertSentToTimes($editor, PostHeldNotification::class, 1);

    // A later post for the same broken channel does not mail again.
    $this->channel->refresh();
    $late = $this->draft($this->user, $this->team, [$this->channel]);
    PostTarget::query()->where('post_id', $late->id)->update(['status' => 'scheduled', 'scheduled_at' => now(), 'due_at' => now()->subSecond()]);
    $this->tick();

    expect($this->target($late)->isHeld())->toBeTrue();
    Notification::assertSentToTimes($this->user, PostHeldNotification::class, 1);

    // A new incident after a reconnect does.
    $this->channel->fresh()->forceFill(['status' => ChannelStatus::Active])->save();
    $this->scheduled($this->user, $this->team, [$this->channel->fresh()], '+1 day');
    $this->channel->fresh()->markReconnectRequired('token_revoked');

    Notification::assertSentToTimes($this->user, PostHeldNotification::class, 2);
});

it('sends the held notification to the database and by mail', function () {
    $this->scheduled($this->user, $this->team, [$this->channel]);
    $this->channel->markReconnectRequired('token_revoked');

    $notification = $this->user->notifications()->sole();

    expect($notification->type)->toBe(PostHeldNotification::class)
        ->and($notification->data['kind'])->toBe('post_held')
        ->and($notification->data['channel_name'])->toBe('Ada on X')
        ->and($notification->data['hold_reason'])->toBe('channel_reconnect_required');

    $mail = (new PostHeldNotification($this->target(Post::query()->firstOrFail())->post, PostTarget::query()->firstOrFail()))->toMail($this->user);

    expect($mail->subject)->toBe('Ada on X needs to be reconnected')->and($mail->actionUrl)->toContain('/app/channels');
});

it('tells the author once when a post fails for good, not for every retry or channel', function () {
    Notification::fake();

    $second = $this->fakeChannel($this->team, ['name' => 'Second']);
    $post = $this->scheduled($this->user, $this->team, [$this->channel, $second]);
    $this->makeDue($post);

    $this->fake->reconcileUsing = fn () => StepResult::absent();
    $this->fake->on('publish', ...array_fill(0, 10, new TransientError('X is down (HTTP 503).', 503)));

    // Four rounds of retries for both channels: nobody is told yet.
    foreach ([60, 300, 900, 3600] as $wait) {
        $this->tick();
        $this->travel($wait + 1)->seconds();
    }

    Notification::assertNothingSent();

    $this->tick();

    expect(PostTarget::query()->where('post_id', $post->id)->where('status', 'failed')->count())->toBe(2);

    // Two channels failed, one message.
    Notification::assertSentToTimes($this->user, PostFailedNotification::class, 1);

    // A retry by hand that fails again is a new incident.
    $this->fake->on('publish', new PermanentError('X refused the request.'));
    app(RetryTarget::class)->handle($this->user, $post, $this->target($post, $this->channel));

    expect($this->target($post, $this->channel)->status)->toBe(PostTargetStatus::Failed);
    Notification::assertSentToTimes($this->user, PostFailedNotification::class, 2);
});

it('writes the failure notification with the reason and a link to the post', function () {
    $post = $this->scheduled($this->user, $this->team, [$this->channel]);
    $this->makeDue($post);
    $this->fake->on('publish', new PermanentError('X refused the request (HTTP 403): too long.'));
    $this->tick();

    $notification = $this->user->notifications()->sole();

    expect($notification->type)->toBe(PostFailedNotification::class)
        ->and($notification->data['post_id'])->toBe($post->id)
        ->and($notification->data['error_class'])->toBe('user_error')
        ->and($notification->data['message'])->toBe('X refused the request (HTTP 403): too long.')
        ->and($notification->data['url'])->toContain("/app/posts/{$post->id}/edit");

    $mail = (new PostFailedNotification($post->fresh(), $this->target($post)))->toMail($this->user);

    expect($mail->subject)->toBe('Your post to Ada on X did not go out');
});

it('lets the author retry a post held because the platform refused our app, without waiting for the recheck', function () {
    $post = $this->scheduled($this->user, $this->team, [$this->channel]);
    $this->makeDue($post);

    $this->fake->on('publish', new AppCredentialsError("Zenister's X API plan does not allow this right now.", 402));
    $this->tick();

    $target = $this->target($post);

    expect($target->isHeld())->toBeTrue()
        ->and($target->hold_reason)->toBe(HoldReason::AppCredentials)
        ->and($target->due_at->isAfter(now()))->toBeTrue()
        ->and(RetryTarget::retryable($target))->toBeTrue();

    // Credits topped up: Retry publishes right away.
    app(RetryTarget::class)->handle($this->user, $post, $target);

    expect($this->target($post)->status)->toBe(PostTargetStatus::Published)
        ->and($this->target($post)->hold_reason)->toBeNull();
});

it('does not offer retry for a post held for the channel', function () {
    $post = $this->scheduled($this->user, $this->team, [$this->channel], '+1 hour');
    $this->channel->markReconnectRequired('token_revoked');

    expect(RetryTarget::retryable($this->target($post)))->toBeFalse();

    app(RetryTarget::class)->handle($this->user, $post, $this->target($post));
})->throws(InvalidPostState::class);
