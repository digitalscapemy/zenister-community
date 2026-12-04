<?php

namespace App\Flows\Inbox;

use App\Flows\Contracts\IncomingMessage;

/**
 * A plain IncomingMessage: what an InboxGateway can return from
 * `message()`, and what the tests build.
 */
final readonly class MessageData implements IncomingMessage
{
    public function __construct(
        public int $teamId,
        public string $threadId,
        public string $messageId,
        public string $kind,
        public string $channelId,
        public string $text,
        public string $authorId,
        public ?string $authorName = null,
        public bool $fromSelf = false,
        public bool $sentByFlow = false,
        public ?string $postUrl = null,
    ) {}

    public function teamId(): int
    {
        return $this->teamId;
    }

    public function threadId(): string
    {
        return $this->threadId;
    }

    public function messageId(): string
    {
        return $this->messageId;
    }

    public function kind(): string
    {
        return $this->kind;
    }

    public function channelId(): string
    {
        return $this->channelId;
    }

    public function text(): string
    {
        return $this->text;
    }

    public function authorId(): string
    {
        return $this->authorId;
    }

    public function authorName(): ?string
    {
        return $this->authorName;
    }

    public function fromSelf(): bool
    {
        return $this->fromSelf;
    }

    public function sentByFlow(): bool
    {
        return $this->sentByFlow;
    }

    public function postUrl(): ?string
    {
        return $this->postUrl;
    }
}
