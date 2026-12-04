<?php

namespace App\Mcp\Support;

use App\Entitlements\Entitlements;
use App\Entitlements\Feature;
use App\Enums\TeamPermission;
use App\Insights\DateRange;
use App\Insights\InsightsHistory;
use App\Insights\InsightsPolicy;
use App\Insights\InsightsReport;
use App\Mcp\McpContext;
use App\Models\Channel;
use App\Posts\ScheduleTime;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\JsonSchema\JsonSchema;

/**
 * What the insights tools share: who may read insights, the period a call
 * asks for (whole days in the workspace's timezone) and the channel filter.
 */
final class InsightsPeriod
{
    public const PRESETS = ['7d', '30d', '90d', 'this_month', 'last_month'];

    /**
     * @return array<string, mixed>
     */
    public static function schema(JsonSchema $schema): array
    {
        return [
            'range' => $schema->string()->enum(self::PRESETS)->description('A preset period. Default "30d". Do not send it together with `from` and `to`.'),
            'from' => $schema->string()->description('First day, "YYYY-MM-DD", in the workspace\'s timezone. Needs `to`.'),
            'to' => $schema->string()->description('Last day, "YYYY-MM-DD", included.'),
            'channel' => $schema->string()->description('Only this channel: a channel_id, or a platform, handle or name that matches exactly one channel.'),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public static function rules(): array
    {
        return [
            'range' => ['sometimes', 'nullable', 'in:'.implode(',', self::PRESETS), 'prohibits:from,to'],
            'from' => ['required_with:to', 'nullable', 'date_format:Y-m-d'],
            'to' => ['required_with:from', 'nullable', 'date_format:Y-m-d', 'after_or_equal:from'],
            'channel' => ['sometimes', 'nullable'],
        ];
    }

    /**
     * Refused, never bent: a period that is too long, or one that starts
     * before the history the plan includes.
     *
     * @param  array<string, mixed>  $input
     */
    public static function resolve(McpContext $context, array $input): DateRange
    {
        $plan = app(Entitlements::class)->for($context->team);
        $plan->ensureFeature(Feature::Insights);
        $context->requirePermission(TeamPermission::ViewInsights, 'see insights');

        if (isset($input['from'], $input['to'])) {
            $days = (int) CarbonImmutable::parse($input['from'])->diffInDays(CarbonImmutable::parse($input['to'])) + 1;

            if ($days > InsightsPolicy::maxRangeDays()) {
                throw new ToolError('validation_failed', 'A period can be at most '.InsightsPolicy::maxRangeDays().' days.', 422);
            }
        }

        $range = DateRange::resolve($input['range'] ?? null, $input['from'] ?? null, $input['to'] ?? null, ScheduleTime::zone($context->team));

        app(InsightsHistory::class)->ensure($context->team, $range);

        return $range;
    }

    /**
     * @return array{0: list<string>|null, 1: array<string, mixed>|null} The report's channel filter and the channel it resolved to.
     */
    public static function channel(McpContext $context, mixed $selector): array
    {
        if ($selector === null || $selector === '') {
            return [null, null];
        }

        $channel = app(ChannelSelector::class)->one($context->team, $selector);

        return [[$channel->id], ChannelSelector::summary($channel)];
    }

    /**
     * @return array<string, string>
     */
    public static function names(McpContext $context): array
    {
        return array_column(app(InsightsReport::class)->channels($context->team), 'name', 'id');
    }

    /**
     * @return array<string, mixed>
     */
    public static function present(DateRange $range): array
    {
        return ['from' => $range->fromKey(), 'to' => $range->toKey(), 'days' => $range->days(), 'timezone' => $range->timezone()];
    }

    public static function unknownChannel(Channel $channel): ToolError
    {
        return new ToolError('not_found', "There are no insights for {$channel->name}.", 404);
    }
}
