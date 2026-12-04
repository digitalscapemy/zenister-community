<?php

namespace App\Actions\Batch;

use App\Batch\BatchAccess;
use App\Batch\BatchRows;
use App\Batch\ChannelDefaults;
use App\Models\BatchImport;
use App\Models\User;
use App\Posts\ScheduleTime;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Validation\ValidationException;

/**
 * Change a batch's name, its timezone, its default channels or the
 * platform options its rows use for a channel (ChannelDefaults). All but
 * the name change what every row means, so the rows are checked again.
 *
 * Input, all keys optional: `name`, `timezone`, `channel_ids`,
 * `channel_options` (the whole set: a channel that is left out has none).
 */
class UpdateBatch
{
    public function __construct(private BatchRows $rows, private ChannelDefaults $channelDefaults) {}

    /**
     * @param  array<string, mixed>  $input
     *
     * @throws AuthorizationException|ValidationException
     */
    public function handle(User $actor, BatchImport $batch, array $input): BatchImport
    {
        $access = BatchAccess::for($actor, $batch->team);
        $access->authorize($access->canEdit($batch));

        $recheck = false;

        if (array_key_exists('name', $input)) {
            $batch->name = CreateBatch::name($input['name']);
        }

        if (is_string($input['timezone'] ?? null) && $input['timezone'] !== $batch->timezone) {
            if (! ScheduleTime::isZone($input['timezone'])) {
                throw ValidationException::withMessages(['timezone' => 'That is not a timezone we know.']);
            }

            $batch->timezone = $input['timezone'];
            $recheck = true;
        }

        if (array_key_exists('channel_ids', $input)) {
            $ids = CreateBatch::channelIds($batch->team, $input['channel_ids']);

            if ($ids !== $batch->defaultChannelIds()) {
                $batch->defaults = [...($batch->defaults ?? []), 'channel_ids' => $ids];
                $recheck = true;
            }
        }

        if (array_key_exists('channel_options', $input)) {
            $options = $this->channelDefaults->clean($batch->team, $input['channel_options']);

            if ($options != ChannelDefaults::of($batch->defaults)) {
                $batch->defaults = [...($batch->defaults ?? []), 'channel_options' => $options];
                $recheck = true;
            }
        }

        $batch->save();

        if ($recheck) {
            $this->rows->recheck($batch);
        }

        return $batch->refresh();
    }
}
