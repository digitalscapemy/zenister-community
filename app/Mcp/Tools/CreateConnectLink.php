<?php

namespace App\Mcp\Tools;

use App\Api\Links\ConnectLinks;
use App\Enums\TeamPermission;
use App\Mcp\McpContext;
use App\Mcp\OAuth\Scopes;
use App\Mcp\Support\ChannelSelector;
use App\Mcp\Support\Compact;
use App\Mcp\Support\ToolError;
use App\Posts\ScheduleTime;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\ResponseFactory;

class CreateConnectLink extends ZenisterTool
{
    protected string $name = 'create_connect_link';

    protected string $title = 'Get a link to connect a channel';

    protected string $description = 'You cannot connect a social account yourself: the platform asks the user to sign in. This gives a link, good for a short while, that starts connecting a platform to the workspace, or reconnecting a channel that needs it (`reconnect_channel`; the channel keeps its posts and history). Give the user the `url`. They open it signed in to Zenister as themselves, with a role that may connect channels; the link grants nothing by itself. When they say they are done, call list_channels (or check_channel_health for a reconnect). Refused when the platform is switched off (`connector_disabled`), not in the plan (`connector_not_in_plan`) or the plan has no room for another channel (`plan_limit_reached`). Needs a role that manages channels (admin or owner).';

    protected string $scope = Scopes::CHANNELS_WRITE;

    public function schema(JsonSchema $schema): array
    {
        return [
            'platform' => $schema->string()->description('The platform to connect, e.g. "instagram", "linkedin", "x". Not needed with `reconnect_channel`.'),
            'reconnect_channel' => $schema->string()->description('Reconnect this channel instead of adding one: a channel_id, or a platform, handle or name that matches exactly one channel.'),
            'expires_in_minutes' => $schema->integer()->description('How long the link works, 5 to 1440. Default 30.'),
        ];
    }

    protected function run(Request $request, McpContext $context): ResponseFactory
    {
        $minutes = ConnectLinks::minutes();

        $input = $request->validate([
            'platform' => ['required_without:reconnect_channel', 'nullable', 'string', 'max:40'],
            'reconnect_channel' => ['sometimes', 'nullable'],
            'expires_in_minutes' => ['sometimes', 'nullable', 'integer', "min:{$minutes['min']}", "max:{$minutes['max']}"],
        ]);

        $context->requirePermission(TeamPermission::ConnectChannels, 'connect channels');

        $links = app(ConnectLinks::class);

        $reconnect = isset($input['reconnect_channel'])
            ? app(ChannelSelector::class)->one($context->team, $input['reconnect_channel'])
            : null;

        $platform = strtolower(trim((string) ($input['platform'] ?? $reconnect?->platform)));

        if (! $links->knows($platform)) {
            throw new ToolError('validation_failed', "\"{$platform}\" is not a platform Zenister connects to.", 422, ['field' => 'platform']);
        }

        if ($reconnect !== null && $reconnect->platform !== $platform) {
            throw new ToolError('validation_failed', "{$reconnect->name} is on {$reconnect->platform}, not on {$platform}.", 422, ['field' => 'platform']);
        }

        $link = $links->create($context->team, $platform, $reconnect, isset($input['expires_in_minutes']) ? (int) $input['expires_in_minutes'] : null);
        $expiresAt = $link['expires_at']->toIso8601String();

        return $this->ok(
            $reconnect === null
                ? "Give the user this link to connect {$link['platform_name']}. They open it signed in to Zenister; then call list_channels."
                : "Give the user this link to reconnect {$reconnect->name}. They open it signed in to Zenister; then call check_channel_health.",
            [
                'url' => $link['url'],
                'platform' => $platform,
                'platform_name' => $link['platform_name'],
                'workspace' => $context->team->name,
                'reconnects' => $reconnect === null ? null : ChannelSelector::summary($reconnect),
                // The link is not a credential: the user signs in as themselves and needs a role that connects channels.
                'requires_sign_in' => true,
                'expires_at' => $expiresAt,
                'local_time' => Compact::local($expiresAt, ScheduleTime::zone($context->team)),
                'next' => $reconnect === null ? 'list_channels' : 'check_channel_health',
            ],
        );
    }
}
