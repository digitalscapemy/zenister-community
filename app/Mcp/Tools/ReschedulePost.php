<?php

namespace App\Mcp\Tools;

use App\Actions\Posts\ReschedulePost as ReschedulePostAction;
use App\Mcp\McpContext;
use App\Mcp\OAuth\Scopes;
use App\Mcp\Support\ToolError;
use App\Models\PostTarget;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Support\Str;
use Laravel\Mcp\Request;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Tools\Annotations\IsOpenWorld;

#[IsOpenWorld]
class ReschedulePost extends ZenisterTool
{
    protected string $name = 'reschedule_post';

    protected string $title = 'Reschedule post';

    protected string $description = 'Move a scheduled post to another time. A channel that has its own time moves by the same distance. With `target_id`, only that channel moves. Needs the editor role or higher.';

    protected string $scope = Scopes::POSTS_WRITE;

    public function schema(JsonSchema $schema): array
    {
        return [
            'post_id' => $schema->string()->description('The scheduled post to move.')->required(),
            'at' => $schema->string()->description('The new time, with an offset: "2026-12-01T09:00:00+08:00". Without an offset it is read as wall clock time in `timezone`.')->required(),
            'timezone' => $schema->string()->description('IANA timezone for a time without an offset. Default: the workspace\'s.'),
            'target_id' => $schema->string()->description('Move only this channel\'s target (from get_post).'),
        ];
    }

    protected function run(Request $request, McpContext $context): ResponseFactory
    {
        $input = $request->validate([
            'post_id' => ['required', 'string'],
            'at' => ['required', 'string', 'max:40'],
            'timezone' => ['sometimes', 'nullable', 'timezone:all'],
            'target_id' => ['sometimes', 'nullable', 'string'],
        ]);

        $post = $this->post($context, $input['post_id']);
        $targetId = $input['target_id'] ?? null;

        if ($targetId !== null) {
            $exists = Str::isUuid($targetId) && PostTarget::query()
                ->where('team_id', $context->team->id)
                ->where('post_id', $post->id)
                ->whereKey(strtolower($targetId))
                ->exists();

            if (! $exists) {
                throw new ToolError('not_found', 'This post has no target with that target_id.', 404);
            }

            $targetId = strtolower($targetId);
        }

        $post = app(ReschedulePostAction::class)->handle($context->user, $post, $input['at'], $input['timezone'] ?? null, $targetId);
        $data = $this->present($context, $post);

        return $this->ok("Moved to {$data['local_time']} ({$data['timezone']}).", $data);
    }
}
