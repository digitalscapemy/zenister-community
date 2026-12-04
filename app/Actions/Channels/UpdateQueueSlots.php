<?php

namespace App\Actions\Channels;

use App\Audit\Audit;
use App\Enums\TeamPermission;
use App\Models\Channel;
use App\Models\QueueSlot;
use App\Models\User;
use App\Posts\SlotAllocator;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Replace a channel's weekly queue slots (docs/API.md, E32). Each slot is a
 * weekday (1 = Monday to 7 = Sunday) and a wall clock time ("09:00") read
 * in the workspace's timezone. An empty list clears the queue.
 *
 * Posts that already sit in a slot keep their time; only posts added to
 * the queue from now on follow the new slots.
 */
class UpdateQueueSlots
{
    /** Most slots one channel may have in a week. */
    public const MAX_SLOTS = 200;

    public function __construct(private SlotAllocator $allocator) {}

    /**
     * @param  list<array{weekday: mixed, time: mixed}>  $slots
     * @return list<array{weekday: int, time: string}>
     *
     * @throws AuthorizationException|ValidationException
     */
    public function handle(User $actor, Channel $channel, array $slots): array
    {
        $team = $channel->team;

        if (! $actor->hasTeamPermission($team, TeamPermission::ConfigureChannels)) {
            throw new AuthorizationException('You are not allowed to change queue slots in this workspace.');
        }

        if (count($slots) > self::MAX_SLOTS) {
            throw ValidationException::withMessages(['slots' => 'A channel can have at most '.self::MAX_SLOTS.' queue slots a week.']);
        }

        $wanted = [];

        foreach ($slots as $index => $slot) {
            $weekday = $slot['weekday'] ?? null;
            $time = $slot['time'] ?? null;

            if (! is_numeric($weekday) || (int) $weekday < 1 || (int) $weekday > 7) {
                throw ValidationException::withMessages(["slots.{$index}.weekday" => 'A weekday is a number from 1 (Monday) to 7 (Sunday).']);
            }

            if (! is_string($time) || preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', $time) !== 1) {
                throw ValidationException::withMessages(["slots.{$index}.time" => 'Enter the time as 09:00, in 24 hours.']);
            }

            $key = ((int) $weekday).' '.$time;

            if (isset($wanted[$key])) {
                throw ValidationException::withMessages(["slots.{$index}" => 'That slot is in the list twice.']);
            }

            $wanted[$key] = ['weekday' => (int) $weekday, 'time' => $time];
        }

        DB::transaction(function () use ($actor, $channel, $team, $wanted) {
            $before = QueueSlot::query()->where('channel_id', $channel->id)->count();

            QueueSlot::query()->where('channel_id', $channel->id)->delete();

            foreach ($wanted as $slot) {
                QueueSlot::query()->create([
                    'team_id' => $team->id,
                    'channel_id' => $channel->id,
                    'weekday' => $slot['weekday'],
                    'local_time' => $slot['time'],
                ]);
            }

            Audit::record('channel.queue_slots_updated', $channel, [
                'platform' => $channel->platform,
                'slots' => ['from' => $before, 'to' => count($wanted)],
            ], $team, $channel->name, $actor);
        });

        return $this->allocator->slots($channel);
    }
}
