<?php

namespace App\Mcp\Tools;

use App\Actions\Channels\UpdateQueueSlots;
use App\Mcp\McpContext;
use App\Mcp\OAuth\Scopes;
use App\Mcp\Support\ChannelSelector;
use App\Posts\ScheduleTime;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\ResponseFactory;

class SetQueueSlots extends ZenisterTool
{
    protected string $name = 'set_queue_slots';

    protected string $title = 'Set queue slots';

    protected string $description = 'Replace the whole weekly queue of one channel. Each slot is a weekday (1 = Monday to 7 = Sunday) and a time of day ("09:00", 24 hours) in the workspace\'s timezone. An empty list clears the queue. Posts already in the queue keep their time. Needs a role that may configure channels (admin or owner). Read the current slots with get_queue_slots first: this replaces them all.';

    protected string $scope = Scopes::CHANNELS_WRITE;

    public function schema(JsonSchema $schema): array
    {
        return [
            'channel' => $schema->string()->description('A channel_id, or a platform, handle or name that matches exactly one channel.')->required(),
            'slots' => $schema->array()->items($schema->object([
                'weekday' => $schema->integer()->description('1 = Monday to 7 = Sunday.')->required(),
                'time' => $schema->string()->description('"HH:MM", 24 hours.')->required(),
            ]))->description('The whole week. [] clears the queue.')->required(),
        ];
    }

    protected function run(Request $request, McpContext $context): ResponseFactory
    {
        $input = $request->validate([
            'channel' => ['required'],
            'slots' => ['present', 'array', 'max:'.UpdateQueueSlots::MAX_SLOTS],
            'slots.*' => ['array'],
        ]);

        $channel = app(ChannelSelector::class)->one($context->team, $input['channel'])->setRelation('team', $context->team);

        // The action checks the role and each slot.
        $slots = app(UpdateQueueSlots::class)->handle($context->user, $channel, array_values($input['slots']));

        return $this->ok($slots === [] ? "The queue of {$channel->name} is now empty." : "{$channel->name} now has ".count($slots).' slot(s) a week.', [
            'channel' => ChannelSelector::summary($channel),
            'timezone' => ScheduleTime::zone($context->team),
            'slots' => $slots,
        ]);
    }
}
