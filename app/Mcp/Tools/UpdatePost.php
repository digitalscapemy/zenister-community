<?php

namespace App\Mcp\Tools;

use App\Actions\Posts\SavePost;
use App\Mcp\McpContext;
use App\Mcp\OAuth\Scopes;
use App\Mcp\Support\ChannelSelector;
use App\Mcp\Support\Compact;
use App\Mcp\Support\PostInput;
use App\Mcp\Support\ToolError;
use App\Models\Channel;
use App\Posts\PostValidator;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\ResponseFactory;

class UpdatePost extends ZenisterTool
{
    protected string $name = 'update_post';

    protected string $title = 'Update post';

    protected string $description = 'Change a post\'s text, media, thread, channels or platform options. Only what you send changes; `channels` replaces the whole list of channels (what already went out is never touched). A scheduled post stays scheduled and must still fit its channels, or the change is refused. To change the time use reschedule_post. Editing a failed post puts its failed channels back to draft, ready to be scheduled or published again.';

    protected string $scope = Scopes::POSTS_WRITE;

    public function schema(JsonSchema $schema): array
    {
        return [
            'post_id' => $schema->string()->description('The post to change.')->required(),
            ...PostInput::schema($schema),
            'revision' => $schema->integer()->description('The `revision` from get_post. When given, the change is refused if someone else edited the post since.'),
        ];
    }

    protected function run(Request $request, McpContext $context): ResponseFactory
    {
        $input = $request->validate([
            'post_id' => ['required', 'string'],
            ...PostInput::rules(),
            'revision' => ['sometimes', 'nullable', 'integer', 'min:0'],
        ]);

        $post = $this->post($context, $input['post_id']);
        $resolved = app(PostInput::class)->resolve($context, $request, $post);

        if ($resolved['data'] === []) {
            throw new ToolError('validation_failed', 'Nothing to change: send text, media_ids, thread, channels or options_by_channel.', 422);
        }

        if (isset($input['revision'])) {
            $resolved['data']['revision'] = (int) $input['revision'];
        }

        $post = app(SavePost::class)->handle($context->user, $context->team, $resolved['data'], $post);
        $report = app(PostValidator::class)->validate($post);

        $data = [
            ...$this->present($context, $post),
            'validation' => Compact::validation($report),
        ];

        if ($resolved['channels'] !== null) {
            $data['resolved_channels'] = array_map(fn (Channel $channel) => ChannelSelector::summary($channel), $resolved['channels']);
        }

        return $this->ok('Saved. '.Compact::validationSummary($report), $data);
    }
}
