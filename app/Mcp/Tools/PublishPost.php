<?php

namespace App\Mcp\Tools;

use App\Actions\Posts\PublishPostNow;
use App\Mcp\McpContext;
use App\Mcp\OAuth\Scopes;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Tools\Annotations\IsOpenWorld;

#[IsOpenWorld]
class PublishPost extends ZenisterTool
{
    protected string $name = 'publish_post';

    protected string $title = 'Publish post now';

    protected string $description = 'Publish a draft or scheduled post right now on its channels. This shows up on the real social accounts: only call it when the user asked for it. The post is checked against its channels first. Publishing takes a moment; call get_post afterwards for the result on each channel. Needs the editor role or higher.';

    protected string $scope = Scopes::POSTS_WRITE;

    public function schema(JsonSchema $schema): array
    {
        return [
            'post_id' => $schema->string()->description('The post to publish.')->required(),
        ];
    }

    protected function run(Request $request, McpContext $context): ResponseFactory
    {
        $input = $request->validate(['post_id' => ['required', 'string']]);

        $post = app(PublishPostNow::class)->handle($context->user, $this->post($context, $input['post_id']));
        $data = $this->present($context, $post);

        return $this->ok('Publishing now. The post is '.$data['status'].'; call get_post for the result on each channel.', $data);
    }
}
