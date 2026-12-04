<?php

use App\Enums\TeamRole;
use App\Models\User;
use App\Notifications\Channels\ChannelReconnectNotification;
use App\Notifications\Flows\FlowMessageNotification;
use App\Notifications\NotificationKind;
use App\Notifications\Posts\PostFailedNotification;
use App\Notifications\Preferences;
use Illuminate\Notifications\AnonymousNotifiable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Feature\Flows\Support\BuildsFlows;

uses(BuildsFlows::class);

beforeEach(function () {
    $this->withoutVite();
    [$this->user, $this->team] = $this->workspace();
    $this->commentingPlatform();
    $this->fakeMedia();
    $this->channel = $this->fakeChannel($this->team, ['name' => 'Ada on X']);
    $this->prefs = app(Preferences::class);
});

/*
| The Settings screen
*/
it('shows every kind with what applies until the person chooses otherwise', function () {
    $this->actingAs($this->user)->get('/settings/notifications')->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('settings/notifications')
            ->has('kinds', count(NotificationKind::cases()))
            ->where('kinds.0', [
                'kind' => 'post_failed',
                'group' => 'Posts',
                'label' => 'A post did not go out',
                'description' => 'A channel refused one of your posts for good.',
                'has_in_app' => true,
                'has_email' => true,
                'email_locked' => false,
                'in_app' => true,
                'email' => true,
            ]));

    $all = $this->prefs->for($this->user);

    expect($all['batch_finished'])->toBe(['in_app' => true, 'email' => false])
        ->and($all['after_publish_failed'])->toBe(['in_app' => true, 'email' => false])
        ->and($all['billing_payment_failed'])->toBe(['in_app' => true, 'email' => true])
        ->and($all['billing_receipt'])->toBe(['in_app' => false, 'email' => true])
        ->and(DB::table('notification_preferences')->count())->toBe(0);
});

it('saves a choice for the person who made it, and only for them', function () {
    $other = User::factory()->create();

    $this->actingAs($this->user)
        ->put('/settings/notifications', ['preferences' => ['post_failed' => ['email' => false]]])
        ->assertSessionHasNoErrors()
        ->assertRedirect('/settings/notifications');

    expect($this->prefs->for($this->user)['post_failed'])->toBe(['in_app' => true, 'email' => false])
        ->and($this->prefs->for($other)['post_failed'])->toBe(['in_app' => true, 'email' => true])
        ->and(DB::table('notification_preferences')->where('user_id', $this->user->id)->count())->toBe(1);

    // The other switch of the same kind keeps what it had.
    $this->put('/settings/notifications', ['preferences' => ['post_failed' => ['in_app' => false]]])->assertSessionHasNoErrors();

    expect($this->prefs->for($this->user)['post_failed'])->toBe(['in_app' => false, 'email' => false])
        ->and(DB::table('notification_preferences')->where('user_id', $this->user->id)->count())->toBe(1);

    $this->get('/settings/notifications')->assertInertia(fn (Assert $page) => $page
        ->where('kinds.0.in_app', false)
        ->where('kinds.0.email', false));
});

it('cannot switch off billing-critical and account email', function (string $kind) {
    $this->actingAs($this->user)
        ->put('/settings/notifications', ['preferences' => [$kind => ['email' => false, 'in_app' => false]]])
        ->assertSessionHasNoErrors();

    expect($this->prefs->for($this->user)[$kind]['email'])->toBeTrue()
        ->and($this->prefs->filter($this->user, NotificationKind::from($kind), ['database', 'mail']))->toBe(['mail']);
})->with(['billing_payment_failed', 'billing_subscription_cancelled', 'billing_trial_ending', 'billing_receipt', 'team_invitation']);

it('refuses a kind that does not exist and anything that is not on or off', function () {
    $this->actingAs($this->user);

    $this->put('/settings/notifications', ['preferences' => ['made_up' => ['email' => false]]])->assertSessionHasErrors('preferences');
    $this->put('/settings/notifications', ['preferences' => ['post_failed' => ['email' => 'never']]])->assertSessionHasErrors('preferences.post_failed.email');
    $this->put('/settings/notifications', ['preferences' => ['post_failed' => ['sms' => true]]])->assertSessionHasErrors('preferences.post_failed');
    $this->put('/settings/notifications', [])->assertSessionHasErrors('preferences');

    expect(DB::table('notification_preferences')->count())->toBe(0);
});

it('needs a signed-in person', function () {
    $this->get('/settings/notifications')->assertRedirect(route('login'));
    $this->put('/settings/notifications', ['preferences' => ['post_failed' => ['email' => false]]])->assertRedirect(route('login'));
});

/*
| Respected when sending
*/
it('sends a notification only on the channels the person left on', function () {
    $post = $this->scheduled($this->user, $this->team, [$this->channel]);
    $notification = new PostFailedNotification($post, $this->target($post));

    expect($notification->via($this->user))->toBe(['database', 'mail']);

    $this->prefs->save($this->user, ['post_failed' => ['email' => false]]);
    expect($notification->via($this->user))->toBe(['database']);

    $this->prefs->save($this->user, ['post_failed' => ['in_app' => false, 'email' => true]]);
    expect($notification->via($this->user))->toBe(['mail']);

    $this->prefs->save($this->user, ['post_failed' => ['email' => false]]);
    expect($notification->via($this->user))->toBe([]);

    // Someone else is not affected, and neither is another kind.
    expect($notification->via($this->member($this->team, TeamRole::Editor)))->toBe(['database', 'mail'])
        ->and($this->prefs->filter($this->user, NotificationKind::PostHeld, ['database', 'mail']))->toBe(['database', 'mail']);
});

it('writes nothing to the panel for a kind that is switched off in the app', function () {
    $admin = $this->member($this->team, TeamRole::Admin);
    $this->prefs->save($admin, ['channel_reconnect' => ['in_app' => false, 'email' => false]]);

    $this->channel->markReconnectRequired('token_revoked');

    expect($admin->notifications()->count())->toBe(0)
        ->and($this->user->notifications()->sole()->data['kind'])->toBe('channel_reconnect');
});

it('narrows what a flow asks for to what the person wants', function () {
    $flow = $this->flow($this->user, $this->team, ['type' => 'post_published', 'config' => []], [['type' => 'add_first_comment', 'config' => ['text' => 'Hi']]], enable: false);
    $message = new FlowMessageNotification($flow, 'A post went out', ['database', 'mail'], 'A post was published.');

    expect($message->via($this->user))->toBe(['database', 'mail']);

    $this->prefs->save($this->user, ['flow_message' => ['email' => false]]);

    expect($message->via($this->user))->toBe(['database'])
        // What the flow did not ask for is not added.
        ->and((new FlowMessageNotification($flow, 'A post went out', ['mail'], 'A post was published.'))->via($this->user))->toBe([]);
});

it('leaves a batch\'s email off until it is asked for', function () {
    expect($this->prefs->filter($this->user, NotificationKind::BatchFinished, ['database', 'mail']))->toBe(['database']);

    $this->prefs->save($this->user, ['batch_finished' => ['email' => true]]);

    expect($this->prefs->filter($this->user, NotificationKind::BatchFinished, ['database', 'mail']))->toBe(['database', 'mail']);
});

it('sends everything to an address that is not a person with preferences', function () {
    expect($this->prefs->filter(new AnonymousNotifiable, NotificationKind::TeamInvitation, ['mail']))->toBe(['mail'])
        ->and($this->prefs->filter(new AnonymousNotifiable, NotificationKind::PostFailed, ['database', 'mail']))->toBe(['database', 'mail']);
});

it('tells the notification system which channels were left on', function () {
    Notification::fake();

    $admin = $this->member($this->team, TeamRole::Admin);
    $this->prefs->save($admin, ['channel_reconnect' => ['email' => false]]);

    $this->channel->markReconnectRequired('token_revoked');

    Notification::assertSentTo($admin, ChannelReconnectNotification::class, fn ($notification, array $channels) => $channels === ['database']);
    Notification::assertSentTo($this->user, ChannelReconnectNotification::class, fn ($notification, array $channels) => $channels === ['database', 'mail']);
});
