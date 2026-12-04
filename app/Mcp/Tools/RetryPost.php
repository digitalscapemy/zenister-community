<?php

namespace App\Mcp\Tools;

use App\Actions\Posts\RetryTarget;
use App\Enums\PostTargetStatus;
use App\Mcp\McpContext;
use App\Mcp\OAuth\Scopes;
use App\Mcp\Support\ToolError;
use App\Models\PostTarget;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Tools\Annotations\IsOpenWorld;

#[IsOpenWorld]
class RetryPost extends ZenisterTool
{
    protected string $name = 'retry_post';

    protected string $title = 'Retry failed channels';

    protected string $description = 'Try again on the channels where a post failed. Channels that already published are not touched, so nothing is posted twice. Fix the cause first: a channel with error class "reconnect_required" must be reconnected by the user, and a "user_error" needs update_post. Needs the editor role or higher.';

    protected string $scope = Scopes::POSTS_WRITE;

    public function schema(JsonSchema $schema): array
    {
        return [
            'post_id' => $schema->string()->description('The post with failed channels.')->required(),
            'target_ids' => $schema->array()->items($schema->string())->description('Only these targets (from get_post). Default: every failed target.'),
        ];
    }

    protected function run(Request $request, McpContext $context): ResponseFactory
    {
        $input = $request->validate([
            'post_id' => ['required', 'string'],
            'target_ids' => ['sometimes', 'nullable', 'array', 'max:50'],
            'target_ids.*' => ['uuid'],
        ]);

        $post = $this->post($context, $input['post_id']);
        $wanted = array_map('strtolower', $input['target_ids'] ?? []);

        $targets = PostTarget::query()
            ->where('team_id', $context->team->id)
            ->where('post_id', $post->id)
            ->when($wanted !== [], fn ($query) => $query->whereIn('id', $wanted))
            ->when($wanted === [], fn ($query) => $query->where('status', PostTargetStatus::Failed->value))
            ->get();

        if ($wanted !== [] && $targets->count() !== count(array_unique($wanted))) {
            throw new ToolError('not_found', 'This post has no target with one of those target_ids.', 404);
        }

        if ($targets->isEmpty()) {
            throw new ToolError('invalid_state', 'Nothing on this post has failed, so there is nothing to retry.', 409);
        }

        $action = app(RetryTarget::class);

        foreach ($targets as $target) {
            $post = $action->handle($context->user, $post, $target);
        }

        return $this->ok('Trying again on '.$targets->count().' channel(s). Call get_post for the result.', $this->present($context, $post));
    }
}
