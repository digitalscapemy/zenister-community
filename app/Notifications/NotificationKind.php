<?php

namespace App\Notifications;

/**
 * Every kind of notification Zenister sends. The value is the `kind` in a
 * notification's database payload, and the key a person's preferences are
 * stored under (Settings, Notifications).
 */
enum NotificationKind: string
{
    case PostFailed = 'post_failed';
    case PostHeld = 'post_held';
    case AfterPublishFailed = 'after_publish_failed';
    case BatchFinished = 'batch_finished';
    case ChannelReconnect = 'channel_reconnect';
    case FlowPaused = 'flow_paused';
    case FlowReassigned = 'flow_reassigned';
    case FlowMessage = 'flow_message';
    case WebhookFailing = 'webhook_failing';
    case WebhookDisabled = 'webhook_disabled';
    case UsageNearLimit = 'usage_limit_near';
    case PaymentFailed = 'billing_payment_failed';
    case SubscriptionCancelled = 'billing_subscription_cancelled';
    case TrialEnding = 'billing_trial_ending';
    case Receipt = 'billing_receipt';
    case TeamInvitation = 'team_invitation';

    /** The heading it is listed under in Settings. */
    public function group(): string
    {
        return match ($this) {
            self::PostFailed, self::PostHeld, self::AfterPublishFailed, self::BatchFinished => 'Posts',
            self::ChannelReconnect => 'Channels',
            self::FlowPaused, self::FlowReassigned, self::FlowMessage => 'Flows',
            self::WebhookFailing, self::WebhookDisabled => 'Webhooks',
            self::UsageNearLimit, self::PaymentFailed, self::SubscriptionCancelled, self::TrialEnding, self::Receipt => 'Plan and billing',
            self::TeamInvitation => 'Workspaces',
        };
    }

    public function label(): string
    {
        return match ($this) {
            self::PostFailed => 'A post did not go out',
            self::PostHeld => 'Your posts are waiting for a channel',
            self::AfterPublishFailed => 'Something after publishing failed',
            self::BatchFinished => 'A batch finished scheduling',
            self::ChannelReconnect => 'A channel needs to be reconnected',
            self::FlowPaused => 'A flow was switched off',
            self::FlowReassigned => 'A flow was handed to you',
            self::FlowMessage => 'Messages from flows',
            self::WebhookFailing => 'A webhook endpoint keeps failing',
            self::WebhookDisabled => 'A webhook endpoint was switched off',
            self::UsageNearLimit => 'A plan limit is almost reached',
            self::PaymentFailed => 'A payment failed',
            self::SubscriptionCancelled => 'A plan is ending or has ended',
            self::TrialEnding => 'A trial is about to end',
            self::Receipt => 'Receipts',
            self::TeamInvitation => 'Workspace invitations',
        };
    }

    public function description(): string
    {
        return match ($this) {
            self::PostFailed => 'A channel refused one of your posts for good.',
            self::PostHeld => 'A channel you scheduled posts for has to be reconnected first.',
            self::AfterPublishFailed => 'A first comment, a repost or a delete later did not happen.',
            self::BatchFinished => 'Every row of a batch you scheduled has been handled.',
            self::ChannelReconnect => 'A platform no longer accepts a channel\'s connection. For owners, admins and whoever connected it.',
            self::FlowPaused => 'Zenister paused a flow because its runs kept failing.',
            self::FlowReassigned => 'A flow now acts as you because its member left or lost access.',
            self::FlowMessage => 'What the "Notify people" action of a flow sends you.',
            self::WebhookFailing => 'Events have not reached an endpoint for two days.',
            self::WebhookDisabled => 'Zenister stopped sending events to an endpoint.',
            self::UsageNearLimit => 'A workspace used 80% of a monthly limit. Said once a month.',
            self::PaymentFailed => 'A renewal could not be paid.',
            self::SubscriptionCancelled => 'A paid plan or trial was cancelled, or ended.',
            self::TrialEnding => 'A few days before a trial runs out.',
            self::Receipt => 'The receipt for every payment.',
            self::TeamInvitation => 'Someone invited you to a workspace.',
        };
    }

    /** Whether it can show in the notification panel at all. */
    public function inApp(): bool
    {
        return ! in_array($this, [self::Receipt, self::TeamInvitation], true);
    }

    /** Whether it can be sent by email at all. */
    public function byEmail(): bool
    {
        return $this !== self::AfterPublishFailed;
    }

    /**
     * Billing-critical and account mail: always sent, whatever the
     * preferences say.
     */
    public function emailLocked(): bool
    {
        return in_array($this, [
            self::PaymentFailed,
            self::SubscriptionCancelled,
            self::TrialEnding,
            self::Receipt,
            self::TeamInvitation,
        ], true);
    }

    /**
     * What applies until the person chooses otherwise.
     *
     * @return array{in_app: bool, email: bool}
     */
    public function defaults(): array
    {
        return [
            'in_app' => $this->inApp(),
            // A batch is watched on its own screen: the email is opt-in.
            'email' => $this->byEmail() && $this !== self::BatchFinished,
        ];
    }
}
