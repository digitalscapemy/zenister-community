<?php

namespace App\Flows\Contracts;

/**
 * A comment or a direct message that arrived on a channel, as much of it
 * as Flows needs for the "keyword" trigger. This is the whole contract
 * between the Inbox and Flows on the way in.
 *
 * Two ways for the Inbox to hand one over:
 *
 * 1. Dispatch an event that implements this interface. Flows listens for
 *    the interface, whatever the event class is called.
 * 2. Dispatch `App\Events\Inbox\MessageReceived` with public `teamId`,
 *    `threadId` and `messageId`, and bind App\Flows\Contracts\InboxGateway:
 *    Flows asks the gateway for the message.
 */
interface IncomingMessage
{
    public const COMMENT = 'comment';

    public const DM = 'dm';

    public function teamId(): int;

    /** The inbox thread (a conversation, or the comments of one post). */
    public function threadId(): string;

    /** The inbox message. One flow runs at most once per message. */
    public function messageId(): string;

    /** `comment` or `dm`. */
    public function kind(): string;

    /** The channel (`channels.id`) the message arrived on. */
    public function channelId(): string;

    public function text(): string;

    /** The author's ID on the platform: what "once per person" is counted by. */
    public function authorId(): string;

    public function authorName(): ?string;

    /** Written by the channel's own account. Never sets a flow off. */
    public function fromSelf(): bool;

    /** Sent by a flow (an automatic reply). Never sets a flow off. */
    public function sentByFlow(): bool;

    /** For a comment: the address of the post it is on, when known. */
    public function postUrl(): ?string;
}
