<?php

namespace App\Mcp\Admin\Tools;

use App\Connectors\ConnectorApps;
use App\Connectors\ConnectorCatalog;
use App\Connectors\ConnectorDefinition;
use App\Mcp\Admin\AdminMcpContext;
use App\Settings\Field;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

/**
 * The Connectors page of /admin, as data. Credentials are reported as set
 * or not set, never with their value: not even the non-secret ones, so
 * nothing stored for a platform's developer app ever leaves through here.
 */
#[IsReadOnly]
class ListConnectors extends AdminTool
{
    protected string $name = 'list_connectors';

    protected string $title = 'List connectors';

    protected string $description = 'Every platform Zenister connects to: status (not_configured, configured, enabled), its capability switches (publish, inbox, insights), app review status, and which developer-app credentials are filled in. Credential VALUES are never returned, only whether each is set. Credentials are entered in /admin, never here.';

    public function schema(JsonSchema $schema): array
    {
        return [];
    }

    protected function run(Request $request, AdminMcpContext $context): ResponseFactory
    {
        $apps = app(ConnectorApps::class);

        $data = array_values(array_map(function (ConnectorDefinition $definition) use ($apps): array {
            $connector = $apps->connector($definition->platform);
            $stored = $apps->credentials($definition->platform);

            $capabilities = [];

            foreach (ConnectorDefinition::CAPABILITIES as $capability) {
                if ($definition->supports($capability)) {
                    $capabilities[$capability] = (bool) $connector->getAttribute("{$capability}_enabled");
                }
            }

            return [
                'platform' => $definition->platform,
                'name' => $definition->name,
                'channel' => $definition->channel,
                'status' => $apps->status($definition->platform),
                'enabled' => (bool) $connector->enabled,
                'configured' => $apps->isConfigured($definition->platform),
                'capabilities' => $capabilities,
                'app_review' => $definition->appReview ? $connector->review_status->value : null,
                'credentials' => array_map(fn (Field $field): array => [
                    'field' => $field->name,
                    'label' => $field->label,
                    'required' => $field->required,
                    'secret' => $field->isSecret(),
                    'set' => filled($stored[$field->name] ?? null),
                ], $definition->credentialFields),
            ];
        }, app(ConnectorCatalog::class)->all()));

        $enabled = count(array_filter($data, fn (array $row): bool => $row['status'] === ConnectorApps::STATUS_ENABLED));

        return $this->ok(count($data)." connector(s), {$enabled} enabled.", ['data' => $data]);
    }
}
