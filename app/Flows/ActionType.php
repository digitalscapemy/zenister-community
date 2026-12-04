<?php

namespace App\Flows;

/**
 * What a flow can do. Names follow docs/API.md section 4.12; which trigger
 * allows which action is the table in the product spec section 5.3.
 */
enum ActionType: string
{
    case CreatePost = 'create_post';
    case AddFirstComment = 'add_first_comment';
    case RepostAfter = 'repost_after';
    case DeleteAfter = 'delete_after';
    case SendWebhook = 'send_webhook';
    case Notify = 'notify';
    case ReplyComment = 'reply_comment';
    case SendDm = 'send_dm';

    public function label(): string
    {
        return match ($this) {
            self::CreatePost => 'Create a post',
            self::AddFirstComment => 'Add a first comment',
            self::RepostAfter => 'Post it again later',
            self::DeleteAfter => 'Delete the post later',
            self::SendWebhook => 'Call a webhook',
            self::Notify => 'Notify people',
            self::ReplyComment => 'Reply to the comment',
            self::SendDm => 'Send a direct message',
        };
    }

    public function description(): string
    {
        return match ($this) {
            self::CreatePost => 'Writes a post from your template: as a draft, into the queue, or scheduled a little later.',
            self::AddFirstComment => 'Comments on the post right after it went out.',
            self::RepostAfter => 'Publishes a copy of the post on the same channel after some hours.',
            self::DeleteAfter => 'Takes the post down from the platform after some hours or on a date.',
            self::SendWebhook => 'Sends a signed request with what happened to your own address.',
            self::Notify => 'Tells people in this workspace, in the app and by email.',
            self::ReplyComment => 'Answers the comment that set the flow off.',
            self::SendDm => 'Sends a private message to the person who wrote.',
        };
    }

    /**
     * @return list<TriggerType>
     */
    public function triggers(): array
    {
        return match ($this) {
            self::CreatePost => [TriggerType::SourceItemFound],
            self::AddFirstComment, self::RepostAfter, self::DeleteAfter => [TriggerType::PostPublished],
            self::SendWebhook, self::Notify => TriggerType::cases(),
            self::ReplyComment, self::SendDm => [TriggerType::MessageKeywordMatched],
        };
    }

    public function worksWith(TriggerType $trigger): bool
    {
        return in_array($trigger, $this->triggers(), true);
    }

    /**
     * Whether the action is carried out by the Inbox.
     */
    public function needsInbox(): bool
    {
        return in_array($this, [self::ReplyComment, self::SendDm], true);
    }

    /**
     * Whether running the action a second time does no harm. An action that
     * is not repeatable and was cut off half way is failed instead of tried
     * again, so nothing is ever said twice on a platform.
     */
    public function isRepeatable(): bool
    {
        return ! in_array($this, [self::AddFirstComment, self::ReplyComment, self::SendDm], true);
    }
}
