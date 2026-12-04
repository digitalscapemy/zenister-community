<?php

namespace App\Connectors\Inbox;

/**
 * One thing a platform webhook said, for one account: either a complete
 * message, or "something of this kind changed, ask again".
 */
final readonly class InboxEvent
{
    private function __construct(
        public string $accountExternalId,
        public ?InboxItem $item,
        public ?InboxKind $refresh,
    ) {}

    public static function item(string $accountExternalId, InboxItem $item): self
    {
        return new self($accountExternalId, $item, null);
    }

    /**
     * The payload does not carry enough to store: pull this kind now.
     */
    public static function refresh(string $accountExternalId, InboxKind $kind): self
    {
        return new self($accountExternalId, null, $kind);
    }
}
