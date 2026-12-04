<?php

namespace App\Connectors\Inbox;

/**
 * Who wrote a message, as far as the platform tells.
 */
final readonly class InboxAuthor
{
    public function __construct(
        public ?string $id = null,
        public ?string $name = null,
        public ?string $handle = null,
        public ?string $avatarUrl = null,
        public ?string $profileUrl = null,
    ) {}

    /**
     * @return array{id: string|null, name: string|null, handle: string|null, avatar_url: string|null, profile_url: string|null}
     */
    public function toArray(): array
    {
        return [
            'id' => $this->id,
            'name' => $this->name,
            'handle' => $this->handle,
            'avatar_url' => $this->avatarUrl,
            'profile_url' => $this->profileUrl,
        ];
    }
}
