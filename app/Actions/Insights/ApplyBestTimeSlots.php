<?php

namespace App\Actions\Insights;

use App\Actions\Channels\UpdateQueueSlots;
use App\Models\Channel;
use App\Models\User;
use App\Posts\SlotAllocator;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Validation\ValidationException;

/**
 * Turn "best times" (a weekday and an hour) into weekly queue slots of a
 * channel, on the hour. By default they are added to the slots the channel
 * already has; `$replace` swaps the whole week for them.
 *
 * The slots themselves are written by UpdateQueueSlots, which also checks
 * that the person may configure channels and records the audit event.
 */
class ApplyBestTimeSlots
{
    public function __construct(
        private UpdateQueueSlots $update,
        private SlotAllocator $allocator,
    ) {}

    /**
     * @param  list<array{weekday: int, hour: int}>  $cells
     * @return array{slots: list<array{weekday: int, time: string}>, added: int, already: int}
     *
     * @throws AuthorizationException|ValidationException
     */
    public function handle(User $actor, Channel $channel, array $cells, bool $replace = false): array
    {
        $existing = [];

        foreach ($replace ? [] : $this->allocator->slots($channel) as $slot) {
            $existing["{$slot['weekday']} {$slot['time']}"] = $slot;
        }

        $wanted = $existing;
        $added = $already = 0;

        foreach ($cells as $cell) {
            $slot = ['weekday' => $cell['weekday'], 'time' => sprintf('%02d:00', $cell['hour'])];
            $key = "{$slot['weekday']} {$slot['time']}";

            if (isset($wanted[$key])) {
                $already++;

                continue;
            }

            $wanted[$key] = $slot;
            $added++;
        }

        if (count($wanted) > UpdateQueueSlots::MAX_SLOTS) {
            throw ValidationException::withMessages(['cells' => 'A channel can have at most '.UpdateQueueSlots::MAX_SLOTS.' queue slots a week. Remove some slots on Channels first.']);
        }

        return [
            'slots' => $this->update->handle($actor, $channel, array_values($wanted)),
            'added' => $added,
            'already' => $already,
        ];
    }
}
