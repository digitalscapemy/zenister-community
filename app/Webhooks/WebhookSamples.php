<?php

namespace App\Webhooks;

/**
 * Made-up `data` for a test event, in the shape the real event has
 * (docs/API.md section 5.3). Nothing here is read from a workspace.
 */
final class WebhookSamples
{
    private const POST_ID = '00000000-0000-4000-8000-000000000001';

    private const TARGET_ID = '00000000-0000-4000-8000-000000000002';

    private const CHANNEL_ID = '00000000-0000-4000-8000-000000000003';

    private const THREAD_ID = '00000000-0000-4000-8000-000000000004';

    private const MESSAGE_ID = '00000000-0000-4000-8000-000000000005';

    private const MEDIA_ID = '00000000-0000-4000-8000-000000000006';

    /**
     * @return array<string, mixed>
     */
    public static function for(WebhookEventType $type): array
    {
        return match ($type) {
            WebhookEventType::PostScheduled => ['post' => self::post('scheduled', 'scheduled')],
            WebhookEventType::PostPublished => ['post' => self::post('published', 'published')],
            WebhookEventType::PostPartial => ['post' => self::post('partial', 'failed')],
            WebhookEventType::PostFailed => ['post' => self::post('failed', 'failed')],
            WebhookEventType::PostTargetPublished => ['post_target' => self::target('published')],
            WebhookEventType::PostTargetFailed => ['post_target' => self::target('failed')],
            WebhookEventType::ChannelConnected => ['channel' => self::channel('active'), 'connect_link_id' => null, 'reconnected' => false],
            WebhookEventType::ChannelReconnectRequired => [
                'channel' => self::channel('reconnect_required'),
                'reason' => 'token_revoked',
                'reconnect_url' => url('/'),
            ],
            WebhookEventType::ChannelDisconnected => ['channel' => self::channel('disconnected'), 'initiated_by' => 'member'],
            WebhookEventType::MediaReady => ['media' => self::media('ready')],
            WebhookEventType::MediaFailed => ['media' => self::media('failed')],
            WebhookEventType::ThreadCreated => ['thread' => self::thread('open')],
            WebhookEventType::ThreadUpdated => ['thread' => self::thread('done'), 'changes' => ['status' => ['from' => 'open', 'to' => 'done']]],
            WebhookEventType::MessageReceived => ['message' => self::message(false), 'thread' => self::thread('open')],
            WebhookEventType::MessageFailed => ['message' => self::message(true), 'thread' => self::thread('open')],
            WebhookEventType::FlowRunSucceeded => ['flow_run' => self::flowRun('succeeded')],
            WebhookEventType::FlowRunFailed => ['flow_run' => self::flowRun('failed')],
            WebhookEventType::UsageLimitReached => ['limit' => 'posts_per_month', 'used' => 1000, 'allowed' => 1000, 'upgrade_url' => url('/')],
            default => ['message' => 'This is a test event from Zenister.'],
        };
    }

    /**
     * @return array<string, mixed>
     */
    private static function post(string $status, string $targetStatus): array
    {
        $at = now()->utc()->format('Y-m-d\TH:i:s\Z');

        return [
            'id' => self::POST_ID,
            'status' => $status,
            'text' => 'A sample post from Zenister.',
            'scheduled_at' => $at,
            'published_at' => in_array($status, ['published', 'partial'], true) ? $at : null,
            'timezone' => 'UTC',
            'origin' => 'web',
            'metadata' => (object) [],
            'targets' => [self::target($targetStatus)],
            'created_at' => $at,
            'updated_at' => $at,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private static function target(string $status): array
    {
        $at = now()->utc()->format('Y-m-d\TH:i:s\Z');
        $published = $status === 'published';

        return [
            'id' => self::TARGET_ID,
            'post_id' => self::POST_ID,
            'channel_id' => self::CHANNEL_ID,
            'platform' => 'bluesky',
            'post_type' => 'feed',
            'status' => $status,
            'attempts' => $status === 'failed' ? 1 : 0,
            'scheduled_at' => $at,
            'published_at' => $published ? $at : null,
            'platform_post_id' => $published ? 'sample-post-id' : null,
            'permalink' => $published ? 'https://bsky.app/profile/sample.bsky.social/post/sample' : null,
            'error' => $status !== 'failed' ? null : [
                'class' => 'user_error',
                'code' => 'content_rejected',
                'message' => 'The platform did not accept this post.',
                'action_url' => null,
                'occurred_at' => $at,
            ],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private static function thread(string $status): array
    {
        return [
            'id' => self::THREAD_ID,
            'channel_id' => self::CHANNEL_ID,
            'platform' => 'bluesky',
            'kind' => 'comment',
            'status' => $status,
            'snoozed_until' => null,
            'assignee_member_id' => null,
            'participant' => ['name' => 'Sample Person', 'handle' => '@sample.person'],
            'rating' => null,
            'last_message_preview' => 'What time do you open tomorrow?',
            'last_message_at' => now()->utc()->format('Y-m-d\TH:i:s\Z'),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private static function message(bool $failedReply): array
    {
        return [
            'id' => self::MESSAGE_ID,
            'thread_id' => self::THREAD_ID,
            'kind' => $failedReply ? 'outbound' : 'inbound',
            'text' => $failedReply ? 'We open at 7.' : 'What time do you open tomorrow?',
            'attachments' => [],
            'author' => $failedReply ? ['type' => 'member', 'name' => 'Sample Member'] : ['type' => 'participant', 'name' => 'Sample Person'],
            'status' => $failedReply ? 'failed' : 'received',
            'error' => $failedReply ? ['class' => 'permanent', 'code' => 'platform_rejected', 'message' => 'The platform did not accept this reply.'] : null,
            'sent_at' => now()->utc()->format('Y-m-d\TH:i:s\Z'),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private static function media(string $status): array
    {
        return [
            'id' => self::MEDIA_ID,
            'status' => $status,
            'kind' => 'video',
            'filename' => 'sample-reel.mp4',
            'content_type' => 'video/mp4',
            'size_bytes' => 4_194_304,
            'error' => $status !== 'failed' ? null : ['code' => 'corrupt_file', 'message' => 'This file could not be read. It may be damaged.'],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private static function flowRun(string $status): array
    {
        $at = now()->utc()->format('Y-m-d\TH:i:s\Z');
        $failed = $status === 'failed';

        return [
            'id' => '00000000-0000-4000-8000-000000000007',
            'flow_id' => '00000000-0000-4000-8000-000000000008',
            'status' => $status,
            'trigger' => ['type' => 'post_published', 'summary' => 'A sample post was published'],
            'steps' => [[
                'index' => 0,
                'type' => 'add_first_comment',
                'status' => $status,
                'output' => $failed ? null : ['comment_id' => 'sample-comment-id'],
                'error' => $failed ? ['code' => 'platform_error', 'message' => 'The platform did not accept the comment.'] : null,
            ]],
            'started_at' => $at,
            'finished_at' => $at,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private static function channel(string $status): array
    {
        return [
            'id' => self::CHANNEL_ID,
            'platform' => 'bluesky',
            'name' => 'Sample channel',
            'handle' => '@sample.bsky.social',
            'avatar_url' => null,
            'status' => $status,
            'sets' => [],
        ];
    }
}
