<?php

namespace App\Mcp\Tools;

use App\Connectors\Contracts\Publisher;
use App\Connectors\Runtime\ConnectorRegistry;
use App\Enums\ChannelStatus;
use App\Mcp\McpContext;
use App\Mcp\OAuth\Scopes;
use App\Mcp\Support\Compact;
use App\Models\Channel;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Validation\Rule;
use Laravel\Mcp\Request;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[IsReadOnly]
class ListChannels extends ZenisterTool
{
    protected string $name = 'list_channels';

    protected string $title = 'List channels';

    protected string $description = 'The social accounts connected to the workspace, with their channel_id and health. `status` is active, paused (posts wait) or reconnect_required (the user must reconnect it in Zenister before anything can be published to it).';

    protected string $scope = Scopes::CHANNELS_READ;

    public function schema(JsonSchema $schema): array
    {
        return [
            'platform' => $schema->string()->description('Only this platform, for example "instagram" or "x".'),
            'q' => $schema->string()->description('Part of a name or handle.'),
            'status' => $schema->string()->enum(['active', 'paused', 'reconnect_required'])->description('Only channels in this status.'),
        ];
    }

    protected function run(Request $request, McpContext $context): ResponseFactory
    {
        $input = $request->validate([
            'platform' => ['sometimes', 'nullable', 'string', 'max:50'],
            'q' => ['sometimes', 'nullable', 'string', 'max:100'],
            'status' => ['sometimes', 'nullable', Rule::in(['active', 'paused', 'reconnect_required'])],
        ]);

        $registry = app(ConnectorRegistry::class);
        $platform = isset($input['platform']) ? str_replace([' ', '-'], '_', strtolower(trim($input['platform']))) : '';
        $search = mb_strtolower(ltrim(trim((string) ($input['q'] ?? '')), '@'));

        $channels = Channel::query()
            ->where('team_id', $context->team->id)
            ->connected()
            ->when($platform !== '', fn ($query) => $query->where('platform', $platform))
            ->when(isset($input['status']), fn ($query) => $query->where('status', $input['status']))
            ->orderBy('position')
            ->orderBy('created_at')
            ->get()
            ->filter(fn (Channel $channel) => $search === ''
                || str_contains(mb_strtolower($channel->name), $search)
                || str_contains(mb_strtolower((string) $channel->handle), $search))
            ->values();

        $data = [];

        foreach ($channels as $channel) {
            $known = $registry->has($channel->platform);
            $publisher = $known ? $registry->publisher($channel->platform) : null;

            $data[] = Compact::channel(
                $channel,
                $known ? $registry->get($channel->platform)->manifest()->definition->name : null,
                $publisher instanceof Publisher && $channel->status !== ChannelStatus::ReconnectRequired,
            );
        }

        $attention = $channels->filter(fn (Channel $channel) => $channel->status === ChannelStatus::ReconnectRequired)->count();

        return $this->ok(
            count($data).' connected channel(s)'.($attention > 0 ? ", {$attention} of them must be reconnected by the user." : '.'),
            ['data' => $data],
        );
    }
}
