<?php

namespace App\Mcp\Tools;

use App\Enums\TeamPermission;
use App\Mcp\McpContext;
use App\Mcp\OAuth\Scopes;
use App\Mcp\Support\ChannelSelector;
use App\Mcp\Support\QueueTimes;
use App\Posts\ScheduleTime;
use App\Posts\SlotAllocator;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[IsReadOnly]
class GetQueueSlots extends ZenisterTool
{
    protected string $name = 'get_queue_slots';

    protected string $title = 'Get queue slots';

    protected string $description = 'The weekly queue of one channel: its slots (weekday 1 = Monday to 7 = Sunday, and a time of day in the workspace\'s timezone), how many posts are waiting in it, and the next free slots. A post takes the next free slot with queue_post, or create_post with schedule mode "queue".';

    protected string $scope = Scopes::CHANNELS_READ;

    public function schema(JsonSchema $schema): array
    {
        return [
            'channel' => $schema->string()->description('A channel_id, or a platform, handle or name that matches exactly one channel.')->required(),
        ];
    }

    protected function run(Request $request, McpContext $context): ResponseFactory
    {
        $input = $request->validate(['channel' => ['required']]);

        $context->requirePermission(TeamPermission::ViewChannels, 'see channels');

        $channel = app(ChannelSelector::class)->one($context->team, $input['channel'])->setRelation('team', $context->team);
        $allocator = app(SlotAllocator::class);
        $timezone = ScheduleTime::zone($context->team);
        $slots = $allocator->slots($channel);

        return $this->ok($slots === [] ? "{$channel->name} has no queue slots yet." : count($slots)." slot(s) a week on {$channel->name}.", [
            'channel' => ChannelSelector::summary($channel),
            'timezone' => $timezone,
            'slots' => $slots,
            'waiting' => $allocator->waiting($channel),
            'next' => QueueTimes::present($allocator->upcoming($channel, 3), $timezone),
        ]);
    }
}
