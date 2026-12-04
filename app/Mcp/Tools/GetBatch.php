<?php

namespace App\Mcp\Tools;

use App\Mcp\McpContext;
use App\Mcp\OAuth\Scopes;
use App\Mcp\Support\BatchSummary;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[IsReadOnly]
class GetBatch extends ZenisterTool
{
    protected string $name = 'get_batch';

    protected string $title = 'Get batch';

    protected string $description = 'Where a batch stands: its status (ready, scheduling, completed, failed), how many rows are ready, scheduled or need fixing, the progress of a scheduling run, and the first '.BatchSummary::PROBLEM_ROWS.' rows with a problem and what is wrong with each.';

    protected string $scope = Scopes::POSTS_READ;

    public function schema(JsonSchema $schema): array
    {
        return [
            'batch_id' => $schema->string()->description('The batch, from create_batch.')->required(),
        ];
    }

    protected function run(Request $request, McpContext $context): ResponseFactory
    {
        $input = $request->validate(['batch_id' => ['required', 'string']]);

        $data = BatchSummary::present($context, BatchSummary::find($context, $input['batch_id']));

        return $this->ok("Batch is {$data['status']}: {$data['counts']['scheduled']} scheduled, {$data['counts']['valid']} ready, {$data['counts']['invalid']} need fixing.", $data);
    }
}
