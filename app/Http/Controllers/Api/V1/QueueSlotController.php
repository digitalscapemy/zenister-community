<?php

namespace App\Http\Controllers\Api\V1;

use App\Actions\Channels\UpdateQueueSlots;
use App\Api\ApiContext;
use App\Api\ApiTime;
use App\Api\Input;
use App\Api\Problems\Problem;
use App\Api\PublicId;
use App\Models\Channel;
use App\Posts\ScheduleTime;
use App\Posts\SlotAllocator;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;
use Symfony\Component\HttpFoundation\Response;

/**
 * A channel's queue (docs/API.md section 4.8): its weekly slots, read in
 * the workspace's timezone, and the next free ones. A post takes a slot
 * with `schedule.mode: "queue"`.
 *
 * Slots are real: a test key reads them and never changes them.
 */
class QueueSlotController extends ApiController
{
    public function __construct(private SlotAllocator $allocator) {}

    /**
     * E31 · `GET /channels/{channel_id}/queue_slots`.
     */
    public function show(Request $request): JsonResponse
    {
        Input::query($request, []);

        $context = $this->context($request);

        return response()->json($this->queue($context, $this->channel($request, $context)));
    }

    /**
     * E32 · `PUT /channels/{channel_id}/queue_slots`: the whole week,
     * replaced. Posts already in the queue keep their time.
     */
    public function update(Request $request, UpdateQueueSlots $action): JsonResponse
    {
        $body = Input::body($request, ['slots' => ['*' => ['weekday' => true, 'time' => true]]]);

        $input = Validator::make($body, [
            'slots' => ['present', 'array', 'max:'.UpdateQueueSlots::MAX_SLOTS],
            'slots.*' => ['array'],
            'slots.*.weekday' => ['required', 'integer', 'min:1', 'max:7'],
            'slots.*.time' => ['required', 'string', 'regex:/^([01]\d|2[0-3]):[0-5]\d$/'],
        ])->validate();

        $context = $this->context($request);
        $context->requireLive('change queue slots: channels and their queues are real');

        $channel = $this->channel($request, $context);

        $action->handle($context->actor, $channel, array_values($input['slots']));

        return response()->json($this->queue($context, $channel));
    }

    /**
     * E33 · `GET /channels/{channel_id}/queue_slots/next`: the next free
     * slots, soonest first.
     */
    public function next(Request $request): JsonResponse
    {
        $query = Input::query($request, [
            'count' => ['sometimes', 'integer', 'min:1', 'max:50'],
            'from' => ['sometimes', 'string'],
        ]);

        $context = $this->context($request);
        $channel = $this->channel($request, $context);
        $from = isset($query['from']) ? Input::timestamp('from', $query['from']) : null;

        if ($this->allocator->slots($channel) === []) {
            throw new Problem('no_queue_slots', Response::HTTP_CONFLICT, "No queue slots are set up for {$channel->name}.", [
                'channel_ids' => [PublicId::encode(PublicId::CHANNEL, $channel->id)],
            ]);
        }

        $timezone = ScheduleTime::zone($context->team);

        return response()->json([
            'channel_id' => PublicId::encode(PublicId::CHANNEL, $channel->id),
            'timezone' => $timezone,
            'data' => array_map(fn (CarbonImmutable $at) => [
                'at' => ApiTime::format($at),
                'local_time' => $at->setTimezone($timezone)->toIso8601String(),
            ], $this->allocator->upcoming($channel, (int) ($query['count'] ?? 5), $from)),
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function queue(ApiContext $context, Channel $channel): array
    {
        return [
            'channel_id' => PublicId::encode(PublicId::CHANNEL, $channel->id),
            'timezone' => ScheduleTime::zone($context->team),
            'slots' => $this->allocator->slots($channel),
            // Posts that hold a slot and have not gone out yet.
            'waiting' => $this->allocator->waiting($channel),
        ];
    }

    /**
     * The channel in the path, looked up inside the key's workspace.
     */
    private function channel(Request $request, ApiContext $context): Channel
    {
        $id = $this->id($request, 'channel', PublicId::CHANNEL, 'channel');

        $channel = Channel::query()->where('team_id', $context->team->id)->connected()->find($id)
            ?? throw Problem::notFound('channel', $request->route('channel'));

        return $channel->setRelation('team', $context->team);
    }
}
