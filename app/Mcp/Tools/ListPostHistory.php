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
class ListPostHistory extends ZenisterTool
{
    protected string $name = 'list_post_history';

    protected string $title = 'List post history';

    protected string $description = 'Every post a channel has on its platform, back to its first one, including posts made outside Zenister, with their newest numbers (impressions, engagement, likes, comments, shares, engagement_rate in %). Page through with `offset`. `history` says per channel whether the import of old posts is complete; while it is "importing", older posts and numbers are still arriving. For patterns across many posts use analyze_post_history instead of paging through everything. Only some platforms keep a full history (Threads today); a null number was not reported.';

    protected string $scope = Scopes::INSIGHTS_READ;

    public function schema(JsonSchema $schema): array
    {
        return [
            ...HistoryInput::schema($schema),
            'sort' => $schema->string()->enum(PostHistory::SORTS)->description('Default "published_at" (newest first). A metric sorts highest first.'),
            'q' => $schema->string()->description('Part of the post\'s text.'),
            'limit' => $schema->integer()->description('How many to return, 1 to 100. Default 25.'),
            'offset' => $schema->integer()->description('How many to skip. Default 0.'),
        ];
    }

    protected function run(Request $request, McpContext $context): ResponseFactory
    {
        $input = $request->validate([
            ...HistoryInput::rules(),
            'sort' => ['sometimes', 'nullable', 'in:'.implode(',', PostHistory::SORTS)],
            'q' => ['sometimes', 'nullable', 'string', 'max:100'],
            'limit' => ['sometimes', 'nullable', 'integer', 'min:1', 'max:100'],
            'offset' => ['sometimes', 'nullable', 'integer', 'min:0'],
        ]);

        $resolved = HistoryInput::resolve($context, $input);
        $history = app(PostHistory::class);
        $limit = (int) ($input['limit'] ?? 25);
        $offset = (int) ($input['offset'] ?? 0);

        $result = $history->list($resolved['query'], $resolved['timezone'], $input['sort'] ?? 'published_at', $input['q'] ?? null, $limit, $offset);
        $shown = count($result['data']);

        return $this->ok("{$shown} of {$result['total']} post(s).", [
            'from' => $resolved['from'],
            'to' => $resolved['to'],
            'timezone' => $resolved['timezone'],
            'plan_history_starts' => $resolved['plan_earliest'],
            'channel' => $resolved['channel'],
            'history' => $history->status($context->team, $resolved['channels'], $resolved['timezone']),
            'total' => $result['total'],
            'offset' => $offset,
            'next_offset' => $offset + $shown < $result['total'] ? $offset + $shown : null,
            'data' => $result['data'],
        ]);
    }
}
