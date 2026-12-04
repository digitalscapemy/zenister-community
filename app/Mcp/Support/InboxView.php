<?php

namespace App\Mcp\Support;

use App\Inbox\InboxPresenter;
use App\Mcp\McpContext;
use App\Models\InboxMessage;
use App\Models\InboxThread;
use Illuminate\Support\Str;

/**
 * Conversations and messages as the inbox tools answer with them: the
 * Inbox screen's own shapes (App\Inbox\InboxPresenter), without what only
 * the screen needs.
 */
final class InboxView
{
    /**
     * Expects `channel` and `assignee` loaded.
     *
     * @return array<string, mixed>
     */
    public static function thread(InboxThread $thread, string $timezone): array
    {
        $row = app(InboxPresenter::class)->thread($thread);

        return [
            'id' => $row['id'],
            'kind' => $row['kind'],
            'platform' => $row['platform'],
            'status' => $row['status'],
            // Set while an open conversation is put away until that time.
            'snoozed_until' => $row['snoozed_until'],
            'unread' => $row['unread'],
            'message_count' => $row['message_count'],
            'participant' => ['name' => $row['participant']['name'], 'handle' => $row['participant']['handle']],
            'rating' => $row['rating'],
            'last_message_preview' => $row['last_message_preview'],
            'last_message_at' => $row['last_message_at'],
            'local_time' => Compact::local($row['last_message_at'], $timezone),
            'channel' => ['channel_id' => $row['channel']['id'], 'name' => $row['channel']['name'], 'platform' => $row['channel']['platform']],
            'assignee' => $row['assignee'],
            'external_url' => $row['external_url'],
        ];
    }

    /**
     * Expects `sender` loaded.
     *
     * @return array<string, mixed>
     */
    public static function message(InboxThread $thread, InboxMessage $message): array
    {
        $row = app(InboxPresenter::class)->message($thread, $message, []);

        return [
            'id' => $row['id'],
            'kind' => $row['type'],
            'text' => $row['text'],
            'attachments' => $row['attachments'],
            'author' => $row['author']['name'],
            'status' => $row['status'],
            'error' => $row['error'],
            'removed' => $row['removed'],
            'sent_at' => $row['sent_at'],
            'platform_message_id' => $message->external_id,
            // The platform ID of the message this one answers (a reply to a reply); null when it answers the post or starts the conversation.
            'in_reply_to_platform_message_id' => $message->parent_external_id,
        ];
    }

    /**
     * The conversation an agent named, looked up inside the token's workspace.
     *
     * @throws ToolError not_found
     */
    public static function find(McpContext $context, mixed $id): InboxThread
    {
        $thread = is_string($id) && Str::isUuid($id)
            ? InboxThread::query()->where('team_id', $context->team->id)->with(['channel', 'assignee'])->find(strtolower($id))
            : null;

        return $thread?->setRelation('team', $context->team)
            ?? throw new ToolError('not_found', 'No conversation with that thread_id exists in this workspace.', 404);
    }
}
