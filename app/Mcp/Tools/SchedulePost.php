<?php

namespace App\Mcp\Tools;

use App\Actions\Posts\SchedulePost as SchedulePostAction;
use App\Mcp\McpContext;
use App\Mcp\OAuth\Scopes;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Tools\Annotations\IsOpenWorld;

#[IsOpenWorld]
class SchedulePost extends ZenisterTool
{
    protected string $name = 'schedule_post';

    protected string $title = 'Schedule post';

    protected string $description = 'Give a draft its time: every draft channel of the post is scheduled for `at`. The post is checked against its channels first and refused with the issues if it does not fit. Needs the editor role or higher. For a post that is already scheduled use reschedule_post.';

    protected string $scope = Scopes::POSTS_WRITE;

    public function schema(JsonSchema $schema): array
    {
        return [
            'post_id' => $schema->string()->description('The post to schedule.')->required(),
            'at' => $schema->string()->description('When to publish, with an offset: "2026-12-01T09:00:00+08:00". Without an offset it is read as wall clock time in `timezone`.')->required(),
            'timezone' => $schema->string()->description('IANA timezone for a time without an offset. Default: the workspace\'s.'),
        ];
    }

    protected function run(Request $request, McpContext $context): ResponseFactory
    {
        $input = $request->validate([
            'post_id' => ['required', 'string'],
            'at' => ['required', 'string', 'max:40'],
            'timezone' => ['sometimes', 'nullable', 'timezone:all'],
        ]);

        $post = app(SchedulePostAction::class)->handle(
            $context->user,
            $this->post($context, $input['post_id']),
            $input['at'],
            $input['timezone'] ?? null,
        );

        $data = $this->present($context, $post);

        return $this->ok("Scheduled for {$data['local_time']} ({$data['timezone']}).", $data);
    }
}
