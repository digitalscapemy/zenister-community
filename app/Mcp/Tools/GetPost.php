<?php

namespace App\Mcp\Tools;

use App\Enums\PostStatus;
use App\Mcp\McpContext;
use App\Mcp\OAuth\Scopes;
use App\Mcp\Support\Compact;
use App\Posts\PostValidator;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[IsReadOnly]
class GetPost extends ZenisterTool
{
    protected string $name = 'get_post';

    protected string $title = 'Get post';

    protected string $description = 'One post in full: its text, media, thread, and for every channel the status, the link once published, or the error with its class. Error class "reconnect_required" means the user must reconnect that channel in Zenister; "user_error" means the content must be changed (update_post) before retry_post; "retry" means Zenister is trying again by itself. `allowed_actions` lists what can be done with the post right now.';

    protected string $scope = Scopes::POSTS_READ;

    public function schema(JsonSchema $schema): array
    {
        return [
            'post_id' => $schema->string()->description('The post\'s ID.')->required(),
        ];
    }

    protected function run(Request $request, McpContext $context): ResponseFactory
    {
        $input = $request->validate(['post_id' => ['required', 'string']]);

        $access = $context->access();
        $access->authorize($access->canView());

        $post = $this->post($context, $input['post_id']);
        $data = $this->present($context, $post);

        // What still has to be fixed, for a post that has not gone out everywhere.
        if (! in_array($post->status, [PostStatus::Published, PostStatus::Publishing], true)) {
            $data['validation'] = Compact::validation(app(PostValidator::class)->validate($post));
        }

        $failed = count(array_filter($data['targets'], fn (array $target) => $target['status'] === 'failed'));

        return $this->ok(
            'Post is '.$data['status'].($failed > 0 ? ", failed on {$failed} channel(s)." : '.'),
            $data,
        );
    }
}
