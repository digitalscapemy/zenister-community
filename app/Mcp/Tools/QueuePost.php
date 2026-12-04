<?php

namespace App\Mcp\Tools;

use App\Actions\Posts\QueuePost as QueuePostAction;
use App\Mcp\McpContext;
use App\Mcp\OAuth\Scopes;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\ResponseFactory;

class QueuePost extends ZenisterTool
{
    protected string $name = 'queue_post';

    protected string $title = 'Add post to the queue';

    protected string $description = 'Give a draft (or a scheduled post) the next free slot of each of its channels\' queues. The post is checked against its channels first and refused with the issues if it does not fit. Fails with `no_queue_slots` when a channel has no free slot. Needs the editor role or higher.';

    protected string $scope = Scopes::POSTS_WRITE;

    public function schema(JsonSchema $schema): array
    {
        return [
            'post_id' => $schema->string()->description('The post to add to the queue.')->required(),
        ];
    }

    protected function run(Request $request, McpContext $context): ResponseFactory
    {
        $input = $request->validate(['post_id' => ['required', 'string']]);

        $post = app(QueuePostAction::class)->handle($context->user, $this->post($context, $input['post_id']));
        $data = $this->present($context, $post);

        return $this->ok("Added to the queue. The first channel goes out at {$data['local_time']} ({$data['timezone']}).", $data);
    }
}
