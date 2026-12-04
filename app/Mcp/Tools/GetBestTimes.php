<?php

namespace App\Mcp\Tools;

use App\Entitlements\Feature;
use App\Enums\TeamPermission;
use App\Insights\BestTimes;
use App\Insights\InsightsHistory;
use App\Mcp\McpContext;
use App\Mcp\OAuth\Scopes;
use App\Mcp\Support\InsightsPeriod;
use App\Posts\ScheduleTime;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[IsReadOnly]
class GetBestTimes extends ZenisterTool
{
    private const WEEKDAYS = [1 => 'Monday', 2 => 'Tuesday', 3 => 'Wednesday', 4 => 'Thursday', 5 => 'Friday', 6 => 'Saturday', 7 => 'Sunday'];

    protected string $name = 'get_best_times';

    protected string $title = 'Get the best times to post';

    protected string $description = 'When the workspace\'s own published posts got the most engagement: the best hours of the week, in the workspace\'s timezone (weekday 1 = Monday to 7 = Sunday, hour 0 to 23). `score` compares an hour with what is typical for the workspace (1 = typical, 2 = twice as much). It is measured on this workspace\'s posts only, never a general rule: when `enough` is false too few posts were measured, so say that (`reason` explains) and do not present the hours as advice. Use it to suggest a time for schedule_post, or slots for set_queue_slots.';

    protected string $scope = Scopes::INSIGHTS_READ;

    public function schema(JsonSchema $schema): array
    {
        return [
            'channel' => $schema->string()->description('Only this channel: a channel_id, or a platform, handle or name that matches exactly one channel.'),
        ];
    }

    protected function run(Request $request, McpContext $context): ResponseFactory
    {
        $input = $request->validate(['channel' => ['sometimes', 'nullable']]);

        $this->requireFeature($context, Feature::Insights);
        $context->requirePermission(TeamPermission::ViewInsights, 'see insights');

        [$only, $channel] = InsightsPeriod::channel($context, $input['channel'] ?? null);
        $timezone = ScheduleTime::zone($context->team);

        $report = app(BestTimes::class)->report($context->team, $timezone, $only, app(InsightsHistory::class)->earliest($context->team, $timezone));

        $data = array_map(fn (array $cell) => [
            'weekday' => $cell['weekday'],
            'weekday_name' => self::WEEKDAYS[$cell['weekday']] ?? null,
            'hour' => $cell['hour'],
            'score' => $cell['score'],
            'posts' => $cell['posts'],
        ], $report['top']);

        return $this->ok(
            $report['enough']
                ? count($data).' best hour(s), measured on '.$report['measured'].' post(s).'
                : 'Not enough posts were measured to say when is best. '.($report['reason'] ?? ''),
            [
                'timezone' => $timezone,
                'from' => $report['window']['from'],
                'to' => $report['window']['to'],
                'metric' => 'engagement',
                'channel' => $channel,
                'sample_size' => $report['measured'],
                'enough' => $report['enough'],
                'reason' => $report['reason'],
                'data' => $data,
            ],
        );
    }
}
