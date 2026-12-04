<?php

namespace App\Connectors\Inbox;

/**
 * What can be done to one message on its platform, besides replying.
 */
enum InboxAction: string
{
    case Like = 'like';
    case Unlike = 'unlike';
    case Hide = 'hide';
    case Unhide = 'unhide';
    case Delete = 'delete';

    /**
     * The capability a connector declares to allow this action.
     */
    public function capability(): string
    {
        return match ($this) {
            self::Like, self::Unlike => InboxManifest::LIKE,
            self::Hide, self::Unhide => InboxManifest::HIDE,
            self::Delete => InboxManifest::DELETE,
        };
    }
}
