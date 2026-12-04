<?php

namespace App\Webhooks;

/**
 * Every event an endpoint can subscribe to: docs/API.md section 5.2.
 *
 * All 21 names are known, so an endpoint can already subscribe to them, but
 * only the ones `isLive()` says are sent today. The rest (insights, batch)
 * start arriving when those features call WebhookEvents.
 */
enum WebhookEventType: string
{
    case PostScheduled = 'post.scheduled';
    case PostPublished = 'post.published';
    case PostPartial = 'post.partial';
    case PostFailed = 'post.failed';
    case PostTargetPublished = 'post_target.published';
    case PostTargetFailed = 'post_target.failed';
    case ChannelConnected = 'channel.connected';
    case ChannelReconnectRequired = 'channel.reconnect_required';
    case ChannelDisconnected = 'channel.disconnected';
    case MediaReady = 'media.ready';
    case MediaFailed = 'media.failed';
    case BatchCompleted = 'batch.completed';
    case ThreadCreated = 'thread.created';
    case ThreadUpdated = 'thread.updated';
    case MessageReceived = 'message.received';
    case MessageFailed = 'message.failed';
    case InsightsSynced = 'insights.synced';
    case FlowRunSucceeded = 'flow_run.succeeded';
    case FlowRunFailed = 'flow_run.failed';
    case UsageLimitReached = 'usage.limit_reached';
    case Test = 'webhook.test';

    /** Subscribes an endpoint to everything, including events added later. */
    public const ALL = '*';

    /**
     * Whether something in the app sends this event today.
     */
    public function isLive(): bool
    {
        return in_array($this, [
            self::PostScheduled,
            self::PostPublished,
            self::PostPartial,
            self::PostFailed,
            self::PostTargetPublished,
            self::PostTargetFailed,
            self::ChannelConnected,
            self::ChannelReconnectRequired,
            self::ChannelDisconnected,
            self::MediaReady,
            self::MediaFailed,
            self::BatchCompleted,
            self::ThreadCreated,
            self::ThreadUpdated,
            self::MessageReceived,
            self::MessageFailed,
            self::InsightsSynced,
            // Sent by App\Flows\FlowRunner when a run ends (test runs and skipped runs are not announced).
            self::FlowRunSucceeded,
            self::FlowRunFailed,
            self::UsageLimitReached,
            self::Test,
        ], true);
    }

    /**
     * Whether an endpoint can pick it. The test event is sent on request
     * only, so it is not something to subscribe to.
     */
    public function isSubscribable(): bool
    {
        return $this !== self::Test;
    }

    /**
     * The heading the event is listed under.
     */
    public function group(): string
    {
        return match ($this) {
            self::PostScheduled, self::PostPublished, self::PostPartial, self::PostFailed,
            self::PostTargetPublished, self::PostTargetFailed => 'Posts',
            self::ChannelConnected, self::ChannelReconnectRequired, self::ChannelDisconnected => 'Channels',
            self::MediaReady, self::MediaFailed => 'Media',
            self::BatchCompleted => 'Bulk publishing',
            self::ThreadCreated, self::ThreadUpdated, self::MessageReceived, self::MessageFailed => 'Inbox',
            self::InsightsSynced => 'Insights',
            self::FlowRunSucceeded, self::FlowRunFailed => 'Flows',
            self::UsageLimitReached => 'Plan',
            self::Test => 'Testing',
        };
    }

    /**
     * When it is sent, in one line.
     */
    public function description(): string
    {
        return match ($this) {
            self::PostScheduled => 'A post was scheduled or moved to a new time.',
            self::PostPublished => 'A post went out on every channel.',
            self::PostPartial => 'A post went out on some channels and failed on others.',
            self::PostFailed => 'A post failed on every channel.',
            self::PostTargetPublished => 'A post went out on one channel.',
            self::PostTargetFailed => 'A post failed on one channel for good.',
            self::ChannelConnected => 'A channel was connected or reconnected.',
            self::ChannelReconnectRequired => 'A channel lost its connection and needs to be reconnected.',
            self::ChannelDisconnected => 'A channel was disconnected.',
            self::MediaReady => 'A media file finished processing.',
            self::MediaFailed => 'A media file could not be processed.',
            self::BatchCompleted => 'A bulk import finished.',
            self::ThreadCreated => 'A new conversation arrived in the inbox.',
            self::ThreadUpdated => 'A conversation changed status or owner, or was snoozed.',
            self::MessageReceived => 'A comment, message, review or mention arrived.',
            self::MessageFailed => 'A reply could not be sent.',
            self::InsightsSynced => 'The numbers of a channel were refreshed.',
            self::FlowRunSucceeded => 'A flow finished.',
            self::FlowRunFailed => 'A flow failed.',
            self::UsageLimitReached => 'Something was turned away because a plan limit is used up.',
            self::Test => 'Sent when you press "Send test event".',
        };
    }

    /**
     * The names an endpoint may subscribe to.
     *
     * @return list<string>
     */
    public static function subscribable(): array
    {
        return array_values(array_map(
            fn (self $type) => $type->value,
            array_filter(self::cases(), fn (self $type) => $type->isSubscribable()),
        ));
    }

    /**
     * The list for a picker: every event with its group, description and
     * whether it is sent today.
     *
     * @return list<array{name: string, group: string, description: string, live: bool}>
     */
    public static function catalog(): array
    {
        $catalog = [];

        foreach (self::cases() as $type) {
            if ($type->isSubscribable()) {
                $catalog[] = [
                    'name' => $type->value,
                    'group' => $type->group(),
                    'description' => $type->description(),
                    'live' => $type->isLive(),
                ];
            }
        }

        return $catalog;
    }
}
