<?php

namespace App\Mcp\Tools;

use App\Actions\Posts\DeletePost as DeletePostAction;
use App\Mcp\McpContext;
use App\Mcp\OAuth\Scopes;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Tools\Annotations\IsDestructive;

#[IsDestructive]
class DeletePost extends ZenisterTool
{
    protected string $name = 'delete_post';

    protected string $title = 'Delete post';

    protected string $description = 'Delete a post from Zenister. This cannot be undone here. What was already published stays on the platforms; a scheduled post is simply not published. Ask the user before deleting. A contributor can delete their own drafts; anything else needs the editor role or higher.';

    protected string $scope = Scopes::POSTS_WRITE;

    public function schema(JsonSchema $schema): array
    {
        return [
            'post_id' => $schema->string()->description('The post to delete.')->required(),
        ];
    }

    protected function run(Request $request, McpContext $context): ResponseFactory
    {
        $input = $request->validate(['post_id' => ['required', 'string']]);

        $post = $this->post($context, $input['post_id']);
        $status = $post->status->value;

        app(DeletePostAction::class)->handle($context->user, $post);

        return $this->ok('Deleted.', ['id' => $post->id, 'deleted' => true, 'was' => $status]);
    }
}
