<?php

namespace App\Mcp\Tools;

use App\Insights\InsightsReport;
use App\Mcp\McpContext;
use App\Mcp\OAuth\Scopes;
use App\Mcp\Support\InsightsPeriod;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[IsReadOnly]
class GetPostInsights extends ZenisterTool
{
    protected string $name = 'get_post_insights';

    protected string $title = 'Get post insights';

    protected string $description = 'The posts published in a period with their newest numbers (impressions, reach, engagement, clicks), one row per channel a post went to. Sort by a metric to find what did best. A number that is null was not reported by the platform. `total` is how many there are in the period.';

    protected string $scope = Scopes::INSIGHTS_READ;

    public function schema(JsonSchema $schema): array
    {
        return [
            ...InsightsPeriod::schema($schema),
            'sort' => $schema->string()->enum(InsightsReport::SORTS)->description('Default "published_at" (newest first). A metric sorts highest first.'),
            'q' => $schema->string()->description('Part of the post\'s text.'),
            'limit' => $schema->integer()->description('How many to return, 1 to 50. Default 10.'),
        ];
    }

    protected function run(Request $request, McpContext $context): ResponseFactory
    {
        $input = $request->validate([
            ...InsightsPeriod::rules(),
            'sort' => ['sometimes', 'nullable', 'in:'.implode(',', InsightsReport::SORTS)],
            'q' => ['sometimes', 'nullable', 'string', 'max:100'],
            'limit' => ['sometimes', 'nullable', 'integer', 'min:1', 'max:50'],
        ]);

        $range = InsightsPeriod::resolve($context, $input);
        [$only, $channel] = InsightsPeriod::channel($context, $input['channel'] ?? null);
        $names = InsightsPeriod::names($context);

        $result = app(InsightsReport::class)->posts($context->team, $range, $only, $input['sort'] ?? 'published_at', $input['q'] ?? null, (int) ($input['limit'] ?? 10));

        $data = array_map(fn (array $post) => [
            'post_id' => $post['post_id'],
            'channel_id' => $post['channel_id'],
            'channel' => $names[$post['channel_id']] ?? null,
            'platform' => $post['platform'],
            'text' => $post['text'],
            'permalink' => $post['permalink'],
            'published_at' => $post['published_at'],
            'metrics' => $post['metrics'],
        ], $result['data']);

        return $this->ok(count($data)." of {$result['total']} post(s) published from {$range->fromKey()} to {$range->toKey()}.", [
            ...InsightsPeriod::present($range),
            'channel' => $channel,
            'total' => $result['total'],
            'data' => $data,
        ]);
    }
}
