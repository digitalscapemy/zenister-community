<?php

namespace App\Mcp\Tools;

use App\Actions\Posts\SavePost;
use App\Mcp\McpContext;
use App\Mcp\OAuth\Scopes;
use App\Mcp\Support\ChannelSelector;
use App\Mcp\Support\Compact;
use App\Mcp\Support\PostInput;
use App\Models\Channel;
use App\Posts\PostValidator;
use App\Posts\ValidationReport;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Support\Facades\DB;
use Laravel\Mcp\Request;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[IsReadOnly]
class ValidatePost extends ZenisterTool
{
    protected string $name = 'validate_post';

    protected string $title = 'Validate post';

    protected string $description = 'Check a post against every channel it goes to, without saving or publishing anything. Give `post_id` to check a saved post, or the same content as create_post to check a post before creating it. The answer lists what is wrong per channel in plain sentences: an "error" blocks scheduling, a "warning" does not.';

    protected string $scope = Scopes::POSTS_READ;

    public function schema(JsonSchema $schema): array
    {
        return [
            'post_id' => $schema->string()->description('A saved post to check. Leave out to check the content given here.'),
            ...PostInput::schema($schema),
        ];
    }

    protected function run(Request $request, McpContext $context): ResponseFactory
    {
        $request->validate(['post_id' => ['sometimes', 'nullable', 'string'], ...PostInput::rules()]);

        $access = $context->access();
        $access->authorize($access->canView());

        if (is_string($request->get('post_id'))) {
            return $this->answer(app(PostValidator::class)->validate($this->post($context, $request->get('post_id'))), null);
        }

        $resolved = app(PostInput::class)->resolve($context, $request);

        // The post is written, checked and taken back: validation reads a real post, and nothing may be left behind.
        DB::beginTransaction();

        try {
            $report = app(PostValidator::class)->validate(
                app(SavePost::class)->handle($context->user, $context->team, $resolved['data']),
            );
        } finally {
            DB::rollBack();
        }

        return $this->answer($report, $resolved['channels']);
    }

    /**
     * @param  list<Channel>|null  $channels
     */
    private function answer(ValidationReport $report, ?array $channels): ResponseFactory
    {
        return $this->ok(Compact::validationSummary($report), [
            ...Compact::validation($report),
            ...($channels === null ? [] : ['resolved_channels' => array_map(fn (Channel $channel) => ChannelSelector::summary($channel), $channels)]),
        ]);
    }
}
