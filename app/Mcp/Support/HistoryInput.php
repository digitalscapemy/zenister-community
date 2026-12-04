<?php

namespace App\Mcp\Support;

use App\Entitlements\Entitlements;
use App\Entitlements\Feature;
use App\Enums\TeamPermission;
use App\Insights\HistoryLimitExceeded;
use App\Insights\InsightsHistory;
use App\Insights\PostHistory;
use App\Mcp\McpContext;
use App\Models\ChannelPost;
use App\Posts\ScheduleTime;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Database\Eloquent\Builder;

/**
 * What the post history tools share: the plan and role checks, the channel,
 * the period (any length, from the first post on, but never before the
 * history the plan includes) and the kinds of posts.
 */
final class HistoryInput
{
    public const KINDS = ['own', 'all', ...ChannelPost::KINDS];

    /**
     * @return array<string, mixed>
     */
    public static function schema(JsonSchema $schema): array
    {
        return [
            'channel' => $schema->string()->description('Only this channel: a channel_id, or a platform, handle or name that matches exactly one channel. Default: every channel.'),
            'from' => $schema->string()->description('First day, "YYYY-MM-DD", in the workspace\'s timezone. Default: the first post (or the start of the history the plan includes).'),
            'to' => $schema->string()->description('Last day, "YYYY-MM-DD", included. Default: today.'),
            'kind' => $schema->string()->enum(self::KINDS)->description('Default "own": posts, quotes and replies, without reposts of other people\'s posts. "all" includes reposts.'),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public static function rules(): array
    {
        return [
            'channel' => ['sometimes', 'nullable'],
            'from' => ['sometimes', 'nullable', 'date_format:Y-m-d'],
            'to' => ['sometimes', 'nullable', 'date_format:Y-m-d', 'after_or_equal:from'],
            'kind' => ['sometimes', 'nullable', 'in:'.implode(',', self::KINDS)],
        ];
    }

    /**
     * Check the plan and the role, and build the query.
     *
     * @param  array<string, mixed>  $input
     * @return array{query: Builder<ChannelPost>, timezone: string, channels: list<string>|null, channel: array<string, mixed>|null, from: string|null, to: string|null, plan_earliest: string|null}
     *
     * @throws HistoryLimitExceeded when `from` is before the history the plan includes.
     */
    public static function resolve(McpContext $context, array $input): array
    {
        app(Entitlements::class)->for($context->team)->ensureFeature(Feature::Insights);
        $context->requirePermission(TeamPermission::ViewInsights, 'see insights');

        $timezone = ScheduleTime::zone($context->team);
        $history = app(InsightsHistory::class);
        $earliest = $history->earliest($context->team, $timezone);

        $fromKey = $input['from'] ?? null;

        if ($fromKey !== null && $earliest !== null && $fromKey < $earliest) {
            throw new HistoryLimitExceeded((int) $history->days($context->team), $earliest);
        }

        $fromKey ??= $earliest;
        $toKey = $input['to'] ?? null;

        $from = $fromKey === null ? null : CarbonImmutable::createFromFormat('!Y-m-d', $fromKey, $timezone);
        $to = $toKey === null ? null : CarbonImmutable::createFromFormat('!Y-m-d', $toKey, $timezone);

        [$channels, $channel] = InsightsPeriod::channel($context, $input['channel'] ?? null);

        $kinds = match ($input['kind'] ?? 'own') {
            'own' => ChannelPost::OWN,
            'all' => ChannelPost::KINDS,
            default => [(string) $input['kind']],
        };

        return [
            'query' => app(PostHistory::class)->query(
                $context->team,
                $channels,
                $from instanceof CarbonImmutable ? $from : null,
                $to instanceof CarbonImmutable ? $to->addDay() : null,
                $kinds,
            ),
            'timezone' => $timezone,
            'channels' => $channels,
            'channel' => $channel,
            'from' => $fromKey,
            'to' => $toKey,
            'plan_earliest' => $earliest,
        ];
    }
}
