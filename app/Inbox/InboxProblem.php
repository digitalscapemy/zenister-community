<?php

namespace App\Inbox;

use RuntimeException;

/**
 * Something the inbox refuses to do, with a sentence for the person and a
 * code for the client (the codes of docs/API.md 4.10).
 */
class InboxProblem extends RuntimeException
{
    public function __construct(public readonly string $problem, string $message, public readonly int $status = 422)
    {
        parent::__construct($message);
    }

    public static function notSupported(string $what): self
    {
        return new self('capability_not_supported', "{$what} is not possible for this conversation on its platform.");
    }

    public static function reconnect(string $channel): self
    {
        return new self('channel_reconnect_required', "{$channel} has to be reconnected before you can do this.", 409);
    }

    public static function windowClosed(string $platform): self
    {
        return new self('reply_window_closed', "{$platform} only accepts a reply within 24 hours of the person's last message. Answer on {$platform} itself.", 409);
    }

    public static function disabled(): self
    {
        return new self('inbox_disabled', 'The inbox is switched off for this platform.', 409);
    }

    public static function forbidden(string $message = 'Your role cannot do this in this workspace.'): self
    {
        return new self('forbidden', $message, 403);
    }
}
