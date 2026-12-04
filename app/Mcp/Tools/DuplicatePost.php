<?php

namespace App\Mcp\Tools;

use App\Actions\Posts\DuplicatePost as DuplicatePostAction;
use App\Mcp\McpContext;
use App\Mcp\OAuth\Scopes;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\ResponseFactory;

class DuplicatePost extends ZenisterTool
{
    protected string $name = 'duplicate_post';

    protected string $title = 'Duplicate post';

    protected string $description = 'Copy a post as a new draft of the user\'s own: text, media, thread, channels and their options. The time and the results are not copied, and channels that are no longer connected are left out.';

    protected string $scope = Scopes::POSTS_WRITE;

    public function schema(JsonSchema $schema): array
    {
        return [
            'post_id' => $schema->string()->description('The post to copy.')->required(),
        ];
    }

    protected function run(Request $request, McpContext $context): ResponseFactory
    {
        $input = $request->validate(['post_id' => ['required', 'string']]);

        $copy = app(DuplicatePostAction::class)->handle($context->user, $this->post($context, $input['post_id']));
        $copy->forceFill(['origin' => 'mcp'])->save();

        return $this->ok('Copied as a new draft.', [
            ...$this->present($context, $copy),
            'copied_from' => strtolower($input['post_id']),
        ]);
    }
}
