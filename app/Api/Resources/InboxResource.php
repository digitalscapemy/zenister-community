<?php

namespace App\Api\Resources;

use App\Api\ApiTime;
use App\Api\PublicId;
use App\Inbox\InboxPresenter;
use App\Models\InboxMessage;
use App\Models\InboxNote;
use App\Models\InboxThread;
use App\Models\SavedReply;

/**
 * The Thread, Message and SavedReply objects of the public API (docs/API.md
 * section 4.10), built from App\Inbox\InboxPresenter, the shape the Inbox
 * screen uses. This class only renames IDs, writes times with a `Z` and
 * leaves out what only the screen needs.
 *
 * Where the app and docs/API.md differ, the app wins: a conversation is
 * `open` or `done`, a snoozed one is `open` with `snoozed_until` set, and
 * a message carries the platform's own flags (`hidden`, `liked`, `removed`).
 */
class InboxResource
{
    public function __construct(private InboxPresenter $presenter) {}

    /**
     * Expects `channel`, `assignee` and `postTarget` loaded.
     *
     * @return array<string, mixed>
     */
    public function thread(InboxThread $thread): array
    {
        $row = $this->presenter->detail($thread);

        return [
            'id' => PublicId::encode(PublicId::THREAD, $thread->id),
            'channel_id' => PublicId::encode(PublicId::CHANNEL, $thread->channel_id),
            'platform' => $row['platform'],
            'kind' => $row['kind'],
            'status' => $row['status'],
            // Set while the conversation is put away: still `open`, but out of the open list until then.
            'snoozed_until' => $thread->isSnoozed() ? ApiTime::format($thread->snoozed_until) : null,
            'assignee_member_id' => PublicId::encode(PublicId::MEMBER, $thread->assignee_id),
            'unread' => $row['unread'],
            'unread_count' => $row['unread_count'],
            'participant' => $row['participant'],
            'subject' => $row['subject'] === null ? null : [
                'post_id' => PublicId::encode(PublicId::POST, $row['subject']['post_id']),
                'post_target_id' => PublicId::encode(PublicId::POST_TARGET, $thread->post_target_id),
                'permalink' => $row['subject']['url'],
                'text_preview' => $row['subject']['excerpt'],
            ],
            'rating' => $row['rating'],
            'message_count' => $row['message_count'],
            'last_message_preview' => $row['last_message_preview'],
            'last_message_at' => ApiTime::format($thread->last_message_at),
            'external_url' => $row['external_url'],
            // What can be done to the conversation on its platform.
            'capabilities' => array_values(array_unique([...($row['can_reply'] ? ['reply'] : []), ...$row['actions']])),
            'reply_blocked' => $row['reply_blocked'],
            'reply_max_chars' => $row['reply_max'],
            'reply_window_ends_at' => ApiTime::format($thread->reply_window_ends_at),
            'created_at' => ApiTime::format($thread->created_at),
            'updated_at' => ApiTime::format($thread->updated_at),
        ];
    }

    /**
     * Expects `sender` loaded on the message, `channel` on the thread.
     *
     * @return array<string, mixed>
     */
    public function message(InboxThread $thread, InboxMessage $message): array
    {
        $row = $this->presenter->message($thread, $message, []);
        $outbound = $row['type'] === 'outbound';

        return [
            'id' => PublicId::encode(PublicId::MESSAGE, $message->id),
            'thread_id' => PublicId::encode(PublicId::THREAD, $thread->id),
            'kind' => $row['type'],
            'text' => $row['text'],
            'attachments' => $row['attachments'],
            'author' => [
                // Who wrote it: the person on the platform, a member, a flow, or the channel itself (answered on the platform).
                'type' => match (true) {
                    ! $outbound => 'participant',
                    $message->sent_by !== null => 'member',
                    $message->sent_via === 'flow' => 'flow',
                    default => 'channel',
                },
                'member_id' => $outbound ? PublicId::encode(PublicId::MEMBER, $message->sent_by) : null,
                'name' => $row['author']['name'],
                'handle' => $row['author']['handle'],
            ],
            'via' => $outbound ? $message->sent_via : null,
            'status' => $row['status'],
            'error' => $row['error'],
            'hidden' => $row['hidden'],
            'liked' => $row['liked'],
            'removed' => $row['removed'],
            'platform_message_id' => $message->external_id,
            // The platform ID of the message this one answers; null when it answers the post or starts the conversation.
            'in_reply_to_platform_message_id' => $message->parent_external_id,
            'external_url' => $row['external_url'],
            'sent_at' => ApiTime::format($message->sent_at),
            'created_at' => ApiTime::format($message->created_at),
        ];
    }

    /**
     * An internal note, in the shape of a message. Expects `author` loaded.
     *
     * @return array<string, mixed>
     */
    public function note(InboxThread $thread, InboxNote $note): array
    {
        $row = $this->presenter->note($note);

        return [
            'id' => PublicId::encode(PublicId::MESSAGE, $note->id),
            'thread_id' => PublicId::encode(PublicId::THREAD, $thread->id),
            'kind' => 'note',
            'text' => $row['text'],
            'attachments' => [],
            'author' => [
                'type' => 'member',
                'member_id' => PublicId::encode(PublicId::MEMBER, $note->author_id),
                'name' => $row['author']['name'],
                'handle' => null,
            ],
            'via' => null,
            'status' => 'sent',
            'error' => null,
            'hidden' => false,
            'liked' => false,
            'removed' => false,
            'platform_message_id' => null,
            'external_url' => null,
            'sent_at' => ApiTime::format($note->created_at),
            'created_at' => ApiTime::format($note->created_at),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public static function savedReply(SavedReply $reply): array
    {
        return [
            'id' => PublicId::encode(PublicId::SAVED_REPLY, $reply->id),
            'title' => $reply->title,
            'text' => $reply->body,
            'usage_count' => $reply->usage_count,
            'created_by' => PublicId::encode(PublicId::MEMBER, $reply->created_by),
            'created_at' => ApiTime::format($reply->created_at),
            'updated_at' => ApiTime::format($reply->updated_at),
        ];
    }
}
