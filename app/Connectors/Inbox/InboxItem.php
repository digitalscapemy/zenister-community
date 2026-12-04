<?php

namespace App\Connectors\Inbox;

use Carbon\CarbonImmutable;

/**
 * One message as a platform reports it: a comment, a reply to one, a
 * direct message, a review, an owner's answer, a mention. Polling and
 * webhooks both produce these, and ingesting the same one twice changes
 * nothing.
 */
final readonly class InboxItem
{
    /**
     * @param  string  $externalId  The platform's ID of the message, unique within the channel.
     * @param  string|null  $threadExternalId  The conversation it belongs to. Null = find it through `parentExternalId`, else the message starts its own.
     * @param  bool  $fromSelf  Written by the channel's own account (in Zenister or anywhere else).
     * @param  InboxAuthor|null  $participant  The other side of the conversation, when it is not the author (our own message in a DM).
     * @param  list<array{type: string, url: string, name?: string, preview_url?: string}>  $attachments  Files that came with the message: `type` is image, video, audio or file (or the platform's own word for it), `url` where it can be opened.
     * @param  array<string, mixed>  $meta  What is needed to act on the message later.
     * @param  array<string, mixed>  $threadMeta  What is needed to reply in the conversation later.
     * @param  bool  $removed  The message was deleted on the platform; only `externalId` matters then.
     */
    public function __construct(
        public InboxKind $kind,
        public string $externalId,
        public CarbonImmutable $sentAt,
        public string $body = '',
        public ?InboxAuthor $author = null,
        public bool $fromSelf = false,
        public ?string $threadExternalId = null,
        public ?string $parentExternalId = null,
        public ?InboxAuthor $participant = null,
        public array $attachments = [],
        public ?string $postExternalId = null,
        public ?string $postUrl = null,
        public ?string $postExcerpt = null,
        public ?int $rating = null,
        public ?string $url = null,
        public ?bool $hidden = null,
        public ?bool $liked = null,
        public array $meta = [],
        public array $threadMeta = [],
        public bool $removed = false,
    ) {}

    public static function removed(InboxKind $kind, string $externalId): self
    {
        return new self($kind, $externalId, CarbonImmutable::now(), removed: true);
    }

    /**
     * A platform's timestamp, or now when it cannot be read.
     */
    public static function time(mixed $value): CarbonImmutable
    {
        try {
            if (is_int($value) || (is_string($value) && ctype_digit($value))) {
                $seconds = (int) $value;

                // Meta's messaging events count milliseconds.
                return CarbonImmutable::createFromTimestampUTC($seconds > 99_999_999_999 ? intdiv($seconds, 1000) : $seconds);
            }

            if (is_string($value) && $value !== '') {
                return CarbonImmutable::parse($value)->utc();
            }
        } catch (\Throwable) {
            // Falls through to now.
        }

        return CarbonImmutable::now();
    }
}
