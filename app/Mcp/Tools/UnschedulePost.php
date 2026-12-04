<?php

namespace App\Mcp\Tools;

use App\Actions\Posts\UnschedulePost as UnschedulePostAction;
use App\Mcp\McpContext;
use App\Mcp\OAuth\Scopes;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\ResponseFactory;

class UnschedulePost extends ZenisterTool
{
    protected string $name = 'unschedule_post';

    protected string $title = 'Move post back to draft';

    protected string $description = 'Take a scheduled post off the schedule: its scheduled and failed channels go back to draft and nothing is published until it is scheduled again. What already went out stays as it is. Needs the editor role or higher.';

    protected string $scope = Scopes::POSTS_WRITE;

    public function schema(JsonSchema $schema): array
    {
        return [
            'post_id' => $schema->string()->description('The scheduled post.')->required(),
        ];
    }

    protected function run(Request $request, McpContext $context): ResponseFactory
    {
        $input = $request->validate(['post_id' => ['required', 'string']]);

        $post = app(UnschedulePostAction::class)->handle($context->user, $this->post($context, $input['post_id']));

        return $this->ok('Moved back to draft. Nothing will be published until it is scheduled again.', $this->present($context, $post));
    }
}
