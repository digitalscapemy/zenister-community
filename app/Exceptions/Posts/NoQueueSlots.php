<?php

namespace App\Exceptions\Posts;

/**
 * "Add to queue" for a channel that has no queue slots, or whose slots are
 * all taken for as far ahead as the queue looks (409).
 */
class NoQueueSlots extends PostException
{
    /**
     * @param  list<string>  $channelIds
     */
    public function __construct(public readonly array $channelIds, string $message)
    {
        parent::__construct($message);
    }

    public function errorCode(): string
    {
        return 'no_queue_slots';
    }

    public function context(): array
    {
        return ['channel_ids' => $this->channelIds];
    }
}
