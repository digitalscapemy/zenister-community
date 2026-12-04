<?php

namespace App\Mcp\Tools;

use App\Actions\Batch\ScheduleBatch as ScheduleBatchAction;
use App\Mcp\McpContext;
use App\Mcp\OAuth\Scopes;
use App\Mcp\Support\BatchSummary;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\ResponseFactory;

class ScheduleBatch extends ZenisterTool
{
    protected string $name = 'schedule_batch';

    protected string $title = 'Schedule batch';

    protected string $description = 'Turn every row of a batch that is ready into a scheduled post. Rows with something wrong stay in the batch. Answers at once; the posts are made in the background and get_batch says how far it is. Safe to call again while it runs. Needs the editor role or higher. Only call it when the user agreed to schedule these posts.';

    protected string $scope = Scopes::POSTS_WRITE;

    public function schema(JsonSchema $schema): array
    {
        return [
            'batch_id' => $schema->string()->description('The batch, from create_batch.')->required(),
        ];
    }

    protected function run(Request $request, McpContext $context): ResponseFactory
    {
        $input = $request->validate(['batch_id' => ['required', 'string']]);

        $batch = app(ScheduleBatchAction::class)->handle($context->user, BatchSummary::find($context, $input['batch_id']));
        $data = BatchSummary::present($context, $batch);

        return $this->ok("Scheduling {$data['counts']['queued']} row(s) in the background. Call get_batch to follow it.", $data);
    }
}
