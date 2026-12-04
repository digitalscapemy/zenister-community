<?php

namespace App\Mcp\Admin\Tools;

use App\Actions\Admin\SaveConnectorApp;
use App\Connectors\ConnectorApps;
use App\Connectors\ConnectorCatalog;
use App\Mcp\Admin\AdminMcpContext;
use App\Mcp\Support\ToolError;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Tools\Annotations\IsIdempotent;

/**
 * The "Connector enabled" switch of /admin's Connectors page, through the
 * same action (SaveConnectorApp) and so the same audit entries. No
 * credential is read or written.
 */
#[IsIdempotent]
class SetConnectorEnabled extends AdminTool
{
    protected string $name = 'set_connector_enabled';

    protected string $title = 'Switch a connector on or off';

    protected string $description = 'Switch a platform\'s connector on or off for every workspace. Off: it is greyed out in Channels and existing channels on it are paused. It can only be switched on when its developer-app credentials are filled in (list_connectors); credentials are entered in /admin. Ask the user before switching one off.';

    public function schema(JsonSchema $schema): array
    {
        return [
            'platform' => $schema->string()->description('The platform, as list_connectors names it.')->required(),
            'enabled' => $schema->boolean()->required(),
        ];
    }

    protected function run(Request $request, AdminMcpContext $context): ResponseFactory
    {
        $input = $request->validate([
            'platform' => ['required', 'string', 'max:64'],
            'enabled' => ['required', 'boolean'],
        ]);

        $definition = app(ConnectorCatalog::class)->get($input['platform'])
            ?? throw new ToolError('not_found', 'No connector for that platform. list_connectors lists them.', 404);

        $apps = app(ConnectorApps::class);
        $enabled = (bool) $input['enabled'];

        if ($enabled && ! $apps->isConfigured($definition->platform)) {
            throw new ToolError('not_configured', "{$definition->name} cannot be switched on: its developer-app credentials are not all filled in. That is done in /admin, Connectors.", 409);
        }

        if ((bool) $apps->connector($definition->platform)->enabled === $enabled) {
            return $this->ok("{$definition->name} is already ".($enabled ? 'on' : 'off').'.', ['platform' => $definition->platform, 'enabled' => $enabled, 'changed' => false]);
        }

        $connector = app(SaveConnectorApp::class)->handle($definition->platform, [], ['enabled' => $enabled], $context->user);

        return $this->ok("{$definition->name} switched ".($connector->enabled ? 'on' : 'off').'.', [
            'platform' => $definition->platform,
            'enabled' => (bool) $connector->enabled,
            'status' => app(ConnectorApps::class)->status($definition->platform),
            'changed' => true,
        ]);
    }
}
