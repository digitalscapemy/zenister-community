<?php

namespace App\Actions\Channels;

use App\Models\Channel;

/**
 * How a finished sign-in ended: with a connected channel, or with several
 * accounts the person still has to choose from.
 */
final readonly class ConnectResult
{
    private function __construct(
        public ?Channel $channel = null,
        public ?AccountSelection $selection = null,
    ) {}

    public static function connected(Channel $channel): self
    {
        return new self(channel: $channel);
    }

    public static function choose(AccountSelection $selection): self
    {
        return new self(selection: $selection);
    }

    public function needsSelection(): bool
    {
        return $this->selection !== null;
    }
}
