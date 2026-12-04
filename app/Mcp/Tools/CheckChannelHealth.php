<?php

namespace App\Mcp\Tools;

use App\Actions\Channels\CheckChannelHealth as CheckChannelHealthAction;
use App\Enums\TeamPermission;
use App\Mcp\McpContext;
use App\Mcp\OAuth\Scopes;
use App\Mcp\Support\ChannelSelector;
use App\Mcp\Support\Compact;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Tools\Annotations\IsOpenWorld;

#[IsOpenWorld]
class CheckChannelHealth extends ZenisterTool
{
    protected string $name = 'check_channel_health';

    protected string $title = 'Check channel health';

    protected string $description = 'Ask the platform right now whether a channel\'s connection still works ("Check now" in Zenister). Use it when a post failed with a connection problem, or after the user says they reconnected a channel. Needs a role that manages channels (admin or owner).';

    protected string $scope = Scopes::CHANNELS_WRITE;

    public function schema(JsonSchema $schema): array
    {
        return [
            'channel' => $schema->string()->description('A channel_id, or a platform, handle or name that matches exactly one channel.')->required(),
        ];
    }

    protected function run(Request $request, McpContext $context): ResponseFactory
    {
        $input = $request->validate(['channel' => ['required']]);

        $context->requirePermission(TeamPermission::ConnectChannels, 'check channel connections');

        $channel = app(ChannelSelector::class)->one($context->team, $input['channel']);
        $problem = app(CheckChannelHealthAction::class)->handle($channel);
        $channel->refresh();

        return $this->ok(
            $problem === null ? "{$channel->name} is connected and healthy." : "{$channel->name} has a problem: {$problem->getMessage()}",
            [
                'healthy' => $problem === null,
                'problem' => $problem?->getMessage(),
                'channel' => Compact::channel($channel),
            ],
        );
    }
}
