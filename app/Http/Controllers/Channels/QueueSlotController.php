<?php

namespace App\Http\Controllers\Channels;

use App\Actions\Channels\UpdateQueueSlots;
use App\Enums\TeamPermission;
use App\Http\Controllers\Controller;
use App\Models\Channel;
use App\Models\QueueSlot;
use App\Models\Team;
use App\Posts\PostAccess;
use App\Posts\ScheduleTime;
use App\Posts\SlotAllocator;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

/**
 * A channel's queue, as JSON for the slot editor on Channels and for "Next
 * free slot" in the composer (docs/API.md section 4.8). Slots are weekly
 * wall clock times in the workspace's timezone.
 */
class QueueSlotController extends Controller
{
    public function __construct(private SlotAllocator $allocator) {}

    /**
     * The channel's weekly slots, how many posts wait in its queue and the
     * next free slots.
     */
    public function show(Request $request): JsonResponse
    {
        Gate::authorize('workspace', TeamPermission::ViewChannels);

        return response()->json($this->queue($request, $this->channel($request)));
    }

    /**
     * Replace the channel's slots. Posts already in the queue keep their time.
     */
    public function update(Request $request, UpdateQueueSlots $action): JsonResponse
    {
        $input = $request->validate([
            'slots' => ['present', 'array', 'max:'.UpdateQueueSlots::MAX_SLOTS],
            'slots.*' => ['array'],
            'slots.*.weekday' => ['required', 'integer', 'min:1', 'max:7'],
            'slots.*.time' => ['required', 'string', 'regex:/^([01]\d|2[0-3]):[0-5]\d$/'],
        ]);

        $channel = $this->channel($request);

        $action->handle($request->user(), $channel, array_values($input['slots']));

        return response()->json($this->queue($request, $channel));
    }

    /**
     * The next free slots of one channel.
     */
    public function next(Request $request): JsonResponse
    {
        Gate::authorize('workspace', TeamPermission::ViewChannels);

        $input = $request->validate([
            'count' => ['sometimes', 'integer', 'min:1', 'max:50'],
            'from' => ['sometimes', 'nullable', 'date'],
        ]);

        $channel = $this->channel($request);
        $team = $this->team($request);
        $timezone = ScheduleTime::zone($team);
        $from = isset($input['from']) ? CarbonImmutable::parse($input['from'], $timezone)->utc() : null;

        if ($this->allocator->slots($channel) === []) {
            return response()->json([
                'message' => "No queue slots are set up for {$channel->name}.",
                'code' => 'no_queue_slots',
                'channel_ids' => [$channel->id],
            ], 409);
        }

        return response()->json([
            'channel_id' => $channel->id,
            'timezone' => $timezone,
            'data' => self::times($this->allocator->upcoming($channel, (int) ($input['count'] ?? 5), $from), $timezone),
        ]);
    }

    /**
     * For several channels at once (default: every connected channel): how
     * many slots each has and the slot a post added to its queue now would
     * get. What the composer shows before "Add to queue" is confirmed.
     */
    public function preview(Request $request): JsonResponse
    {
        $team = $this->team($request);
        $access = PostAccess::for($request->user(), $team);
        $access->authorize($access->canView());

        $input = $request->validate(['channels' => ['sometimes', 'nullable']]);

        $wanted = $input['channels'] ?? null;
        $ids = array_values(array_filter(
            is_array($wanted) ? $wanted : explode(',', (string) $wanted),
            fn ($id) => is_string($id) && preg_match('/^[0-9a-f-]{36}$/i', $id) === 1,
        ));

        $channels = Channel::query()
            ->where('team_id', $team->id)
            ->connected()
            ->when($wanted !== null, fn ($query) => $query->whereIn('id', $ids))
            ->orderBy('position')
            ->orderBy('created_at')
            ->get();

        $counts = QueueSlot::query()
            ->whereIn('channel_id', $channels->pluck('id')->all())
            ->where('active', true)
            ->selectRaw('channel_id, count(*) as total')
            ->groupBy('channel_id')
            ->pluck('total', 'channel_id');

        $timezone = ScheduleTime::zone($team);

        return response()->json([
            'timezone' => $timezone,
            'data' => $channels->map(function (Channel $channel) use ($counts, $timezone, $team) {
                $channel->setRelation('team', $team);
                $slots = (int) ($counts[$channel->id] ?? 0);

                return [
                    'channel_id' => $channel->id,
                    'slots' => $slots,
                    'next' => $slots === 0 ? null : (self::times($this->allocator->upcoming($channel), $timezone)[0] ?? null),
                ];
            })->values(),
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function queue(Request $request, Channel $channel): array
    {
        $timezone = ScheduleTime::zone($this->team($request));

        return [
            'channel_id' => $channel->id,
            'timezone' => $timezone,
            'slots' => $this->allocator->slots($channel),
            'waiting' => $this->allocator->waiting($channel),
            'next' => self::times($this->allocator->upcoming($channel, 3), $timezone),
            'can' => ['update' => $request->user()->hasTeamPermission($this->team($request), TeamPermission::ConfigureChannels)],
        ];
    }

    /**
     * @param  list<CarbonImmutable>  $times
     * @return list<array{at: string, local_time: string}>
     */
    private static function times(array $times, string $timezone): array
    {
        return array_map(fn (CarbonImmutable $at) => [
            'at' => $at->toIso8601String(),
            'local_time' => $at->setTimezone($timezone)->toIso8601String(),
        ], $times);
    }

    private function team(Request $request): Team
    {
        // EnsureTeamMembership has made the workspace in the URL the current one.
        return $request->user()->currentTeam ?? abort(403);
    }

    /**
     * The connected channel in the URL, looked up inside the current
     * workspace. Never by route model binding, so no lookup can skip the
     * workspace.
     */
    private function channel(Request $request): Channel
    {
        $id = $request->route('channel');

        abort_unless(is_string($id) && preg_match('/^[0-9a-f-]{36}$/i', $id) === 1, 404);

        return Channel::query()
            ->where('team_id', $this->team($request)->id)
            ->connected()
            ->findOrFail($id);
    }
}
