<?php

namespace App\Connectors\Inbox;

/**
 * What a reply or an action is aimed at: a conversation, and one message in
 * it. For a reply the message is the one being answered (the newest inbound
 * one).
 */
final readonly class InboxTarget
{
    /**
     * @param  array<string, mixed>  $threadMeta
     * @param  array<string, mixed>  $messageMeta
     */
    public function __construct(
        public InboxKind $kind,
        public string $threadExternalId,
        public ?string $messageExternalId = null,
        public ?string $participantId = null,
        public ?string $participantHandle = null,
        public ?string $postExternalId = null,
        public array $threadMeta = [],
        public array $messageMeta = [],
        public bool $messageFromSelf = false,
    ) {}
}
