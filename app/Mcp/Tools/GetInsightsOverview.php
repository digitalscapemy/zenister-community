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
class GetInsightsOverview extends ZenisterTool
{
    protected string $name = 'get_insights_overview';

    protected string $title = 'Get insights overview';

    protected string $description = 'Totals for a period (impressions, reach, engagement, clicks, followers), the same totals for the period right before it, how many posts went out, and one row per channel. A number that is null was not reported by the platform: say "not available", never zero. `synced_at` says how fresh the numbers are. Set `daily` to true for one row per day.';

    protected string $scope = Scopes::INSIGHTS_READ;

    public function schema(JsonSchema $schema): array
    {
        return [
            ...InsightsPeriod::schema($schema),
            'daily' => $schema->boolean()->description('true = include one row per day. Default false.'),
        ];
    }

    protected function run(Request $request, McpContext $context): ResponseFactory
    {
        $input = $request->validate([...InsightsPeriod::rules(), 'daily' => ['sometimes', 'nullable', 'boolean']]);

        $range = InsightsPeriod::resolve($context, $input);
        [$only, $channel] = InsightsPeriod::channel($context, $input['channel'] ?? null);

        $report = app(InsightsReport::class);
        $summary = $report->summary($context->team, $range, $only);
        $names = InsightsPeriod::names($context);

        $channels = [];

        foreach ($report->channelRows($context->team, $range) as $row) {
            if ($only !== null && ! in_array($row['channel_id'], $only, true)) {
                continue;
            }

            $channels[] = [
                'channel_id' => $row['channel_id'],
                'name' => $names[$row['channel_id']] ?? null,
                'totals' => $row['totals'],
                'follower_change' => $row['follower_change'],
                'posts_published' => $row['posts'],
            ];
        }

        return $this->ok("Insights for {$range->fromKey()} to {$range->toKey()}: {$summary['posts_published']} post(s) published.", [
            ...InsightsPeriod::present($range),
            'channel' => $channel,
            'synced_at' => $summary['synced_at'],
            'totals' => $summary['totals'],
            'previous' => $summary['previous'],
            'follower_change' => $summary['follower_change'],
            'posts_published' => $summary['posts_published'],
            'previous_posts_published' => $summary['previous_posts_published'],
            'channels' => $channels,
            ...(($input['daily'] ?? false) ? ['daily' => $summary['daily']] : []),
        ]);
    }
}
