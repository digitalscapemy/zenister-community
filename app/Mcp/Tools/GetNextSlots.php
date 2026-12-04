<?php

namespace App\Mcp\Tools;

use App\Enums\TeamPermission;
use App\Mcp\McpContext;
use App\Mcp\OAuth\Scopes;
use App\Mcp\Support\ChannelSelector;
use App\Mcp\Support\QueueTimes;
use App\Mcp\Support\ToolError;
use App\Posts\ScheduleTime;
use App\Posts\SlotAllocator;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[IsReadOnly]
class GetNextSlots extends ZenisterTool
{
    protected string $name = 'get_next_slots';

    protected string $title = 'Get next free queue slots';

    protected string $description = 'The next free slots of one channel\'s queue, soonest first: when a post added to the queue now would go out. Fails with `no_queue_slots` when the channel has no slots; set them with set_queue_slots, or schedule with a time instead.';

    protected string $scope = Scopes::CHANNELS_READ;

    public function schema(JsonSchema $schema): array
    {
        return [
            'channel' => $schema->string()->description('A channel_id, or a platform, handle or name that matches exactly one channel.')->required(),
            'count' => $schema->integer()->description('How many slots, 1 to 50. Default 5.'),
        ];
    }

    protected function run(Request $request, McpContext $context): ResponseFactory
    {
        $input = $request->validate([
            'channel' => ['required'],
            'count' => ['sometimes', 'nullable', 'integer', 'min:1', 'max:50'],
        ]);

        $context->requirePermission(TeamPermission::ViewChannels, 'see channels');

        $channel = app(ChannelSelector::class)->one($context->team, $input['channel'])->setRelation('team', $context->team);
        $allocator = app(SlotAllocator::class);

        if ($allocator->slots($channel) === []) {
            throw new ToolError('no_queue_slots', "No queue slots are set up for {$channel->name}.", 409, ['channel_ids' => [$channel->id]]);
        }

        $timezone = ScheduleTime::zone($context->team);
        $next = QueueTimes::present($allocator->upcoming($channel, (int) ($input['count'] ?? 5)), $timezone);

        return $this->ok($next === [] ? "Every slot of {$channel->name} is taken." : "The next free slot of {$channel->name} is {$next[0]['local_time']}.", [
            'channel' => ChannelSelector::summary($channel),
            'timezone' => $timezone,
            'data' => $next,
        ]);
    }
}
