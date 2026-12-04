<?php

namespace App\Mcp\Tools;

use App\Insights\PostHistory;
use App\Mcp\McpContext;
use App\Mcp\OAuth\Scopes;
use App\Mcp\Support\HistoryInput;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[IsReadOnly]
class AnalyzePostHistory extends ZenisterTool
{
    protected string $name = 'analyze_post_history';

    protected string $title = 'Analyze post history';

    protected string $description = 'Patterns across a channel\'s whole post history (back to its first post, including posts made outside Zenister), worked out on the server so thousands of posts fit in one answer: totals, averages and medians; engagement rate (engagement / impressions, %); the same per month, weekday, hour of day (workspace timezone), media type, text length and kind; the top posts by engagement and by engagement rate (only posts seen at least as often as the median), and the weakest. `history` says per channel whether the import of old posts is complete: while it is "importing", say the analysis is not final. Only some platforms keep a full history (Threads today).';

    protected string $scope = Scopes::INSIGHTS_READ;

    public function schema(JsonSchema $schema): array
    {
        return [
            ...HistoryInput::schema($schema),
            'top' => $schema->integer()->description('How many top posts to name, 1 to 20. Default 10.'),
        ];
    }

    protected function run(Request $request, McpContext $context): ResponseFactory
    {
        $input = $request->validate([
            ...HistoryInput::rules(),
            'top' => ['sometimes', 'nullable', 'integer', 'min:1', 'max:20'],
        ]);

        $resolved = HistoryInput::resolve($context, $input);
        $history = app(PostHistory::class);

        $analysis = $history->analyze($resolved['query'], $resolved['timezone'], (int) ($input['top'] ?? 10));
        $status = $history->status($context->team, $resolved['channels'], $resolved['timezone']);
        $importing = array_filter($status, fn (array $channel) => ! in_array($channel['history'], ['complete', 'not_supported'], true));

        $summary = "{$analysis['posts']} post(s) analysed".($importing === [] ? '.' : '; older posts are still being imported, so this is not final.');

        return $this->ok($summary, [
            'from' => $resolved['from'],
            'to' => $resolved['to'],
            'timezone' => $resolved['timezone'],
            'plan_history_starts' => $resolved['plan_earliest'],
            'channel' => $resolved['channel'],
            'history' => $status,
            ...$analysis,
        ]);
    }
}
