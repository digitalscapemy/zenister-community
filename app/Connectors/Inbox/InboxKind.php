<?php

namespace App\Connectors\Inbox;

/**
 * The four kinds of conversation the inbox holds, in one model.
 */
enum InboxKind: string
{
    /** A comment on one of the channel's posts, with its replies. */
    case Comment = 'comment';

    /** A private conversation with one person. */
    case DirectMessage = 'dm';

    /** A review of a location, with the owner's answer. */
    case Review = 'review';

    /** A post by someone else that names the channel. */
    case Mention = 'mention';

    public function label(): string
    {
        return match ($this) {
            self::Comment => 'Comment',
            self::DirectMessage => 'Direct message',
            self::Review => 'Review',
            self::Mention => 'Mention',
        };
    }
}
