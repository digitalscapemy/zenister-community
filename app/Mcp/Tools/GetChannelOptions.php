<?php

namespace App\Mcp\Tools;

use App\Connectors\Contracts\Publisher;
use App\Connectors\Manifest\OptionField;
use App\Connectors\Manifest\PostType;
use App\Connectors\Runtime\ChannelContexts;
use App\Connectors\Runtime\ConnectorRegistry;
use App\Mcp\McpContext;
use App\Mcp\OAuth\Scopes;
use App\Mcp\Support\ChannelSelector;
use App\Mcp\Support\ToolError;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[IsReadOnly]
class GetChannelOptions extends ZenisterTool
{
    protected string $name = 'get_channel_options';

    protected string $title = 'Get channel options';

    protected string $description = 'What one channel can publish and its limits (text length, how many files), whether it supports threads, and the platform options a post to it takes (`options_by_channel`). For an option of type "resource" (a board, a playlist), call again with `resource` set to that option\'s resource name to get the choices.';

    protected string $scope = Scopes::CHANNELS_READ;

    public function schema(JsonSchema $schema): array
    {
        return [
            'channel' => $schema->string()->description('A channel_id, or a platform, handle or name that matches exactly one channel.')->required(),
            'resource' => $schema->string()->description('Name of a resource option whose choices to list, for example "boards".'),
            'depends_on_value' => $schema->string()->description('The value chosen for the option this resource depends on, when the option says `depends_on`.'),
        ];
    }

    protected function run(Request $request, McpContext $context): ResponseFactory
    {
        $input = $request->validate([
            'channel' => ['required'],
            'resource' => ['sometimes', 'nullable', 'string', 'regex:/^[a-z_]{1,40}$/'],
            'depends_on_value' => ['sometimes', 'nullable', 'string', 'max:200'],
        ]);

        $channel = app(ChannelSelector::class)->one($context->team, $input['channel']);
        $registry = app(ConnectorRegistry::class);

        $publisher = $registry->has($channel->platform) ? $registry->publisher($channel->platform) : null;

        if (! $publisher instanceof Publisher) {
            throw new ToolError('connector_disabled', "Publishing to {$channel->name} is not available right now.", 409, ['channel_id' => $channel->id]);
        }

        $manifest = $registry->get($channel->platform)->manifest();
        $contexts = app(ChannelContexts::class);

        if (isset($input['resource'])) {
            $field = collect($manifest->options)->first(fn (OptionField $option) => $option->type === OptionField::RESOURCE && $option->resource === $input['resource']);

            if (! $field instanceof OptionField) {
                throw new ToolError('not_found', "{$manifest->definition->name} has no option with the resource \"{$input['resource']}\".", 404);
            }

            $params = [];

            if ($field->dependsOn !== null) {
                if (! isset($input['depends_on_value'])) {
                    throw new ToolError('validation_failed', "Send depends_on_value: the value chosen for \"{$field->dependsOn}\".", 422);
                }

                $params[$field->dependsOn] = $input['depends_on_value'];
            }

            $choices = [];

            foreach ($publisher->resources($input['resource'], $contexts->for($channel), $params) as $item) {
                if (($item['id'] ?? '') !== '') {
                    $choices[] = ['id' => (string) $item['id'], 'name' => (string) ($item['name'] ?? $item['id'])];
                }
            }

            return $this->ok(count($choices)." choice(s) for \"{$field->label}\" on {$channel->name}.", [
                'channel' => ChannelSelector::summary($channel),
                'option' => $field->name,
                'choices' => $choices,
            ]);
        }

        /** @var array<string, mixed> $limits */
        $limits = rescue(fn () => $publisher->channelLimits($contexts->for($channel)), [], false);

        return $this->ok("What {$channel->name} ({$manifest->definition->name}) can publish.", [
            'channel' => ChannelSelector::summary($channel),
            'post_types' => array_map(fn (PostType $type) => [
                ...$type->toArray(),
                'text_max' => isset($limits['text_max']) ? (int) $limits['text_max'] : $type->textMax,
            ], $manifest->postTypes),
            'thread' => ($manifest->features['thread'] ?? false) === true,
            'options' => array_map(
                fn (OptionField $field) => array_filter($field->toArray(), fn ($value) => $value !== null && $value !== []),
                $manifest->options,
            ),
        ]);
    }
}
