<?php

namespace App\Flows;

use App\Enums\PostTargetStatus;
use App\Models\Channel;
use App\Models\Flow;
use App\Models\FlowRun;
use App\Models\PostTarget;
use App\Models\Source;
use App\Models\SourceItem;
use Illuminate\Support\Str;

/**
 * What a "Test run" is run with. In order of preference:
 *
 *   recent  what set this flow off the last time it really ran;
 *   latest  the newest real thing its trigger is about (the latest item of
 *           its feed, the last post that went out or failed on its channels);
 *   sample  made-up data in the trigger's shape, when nothing real exists yet.
 *
 * A sample has variables to fill templates with but nothing to act on (no
 * post, no message), so only a test that sends nothing can use it.
 */
final class TestTriggers
{
    public const RECENT = 'recent';

    public const LATEST = 'latest';

    public const SAMPLE = 'sample';

    /**
     * @return array{0: TriggerContext, 1: string} The trigger, and where it came from.
     */
    public static function for(Flow $flow): array
    {
        $key = 'test:'.Str::uuid();

        $last = FlowRun::query()
            ->where('flow_id', $flow->id)
            ->where('is_test', false)
            ->latest()
            ->latest('id')
            ->first();

        if ($last !== null && ($last->context['type'] ?? null) === $flow->trigger_type->value) {
            return [self::rekey(TriggerContext::fromArray($last->context), $key), self::RECENT];
        }

        $real = self::latest($flow);

        if ($real !== null) {
            return [self::rekey($real, $key), self::LATEST];
        }

        return [self::sample($flow, $key), self::SAMPLE];
    }

    /**
     * The newest real thing the flow's trigger is about.
     */
    private static function latest(Flow $flow): ?TriggerContext
    {
        $config = $flow->trigger_config ?? [];

        if ($flow->trigger_type === TriggerType::SourceItemFound) {
            $source = is_string($config['source_id'] ?? null)
                ? Source::query()->where('team_id', $flow->team_id)->find($config['source_id'])
                : null;

            $item = $source === null ? null : SourceItem::query()
                ->where('source_id', $source->id)
                ->orderByRaw('coalesce(published_at, created_at) desc')
                ->first();

            return $source === null || $item === null ? null : TriggerContexts::forItem($source, $item);
        }

        if ($flow->trigger_type === TriggerType::MessageKeywordMatched) {
            // Messages belong to the Inbox; a test uses the flow's last real run or a sample.
            return null;
        }

        $failed = $flow->trigger_type === TriggerType::PostFailed;
        $channels = array_values(array_filter((array) ($config['channel_ids'] ?? []), 'is_string'));

        $target = PostTarget::query()
            ->where('team_id', $flow->team_id)
            ->where('status', ($failed ? PostTargetStatus::Failed : PostTargetStatus::Published)->value)
            ->when($channels !== [], fn ($query) => $query->whereIn('channel_id', $channels))
            ->with(['post', 'channel'])
            ->orderByDesc($failed ? 'updated_at' : 'published_at')
            ->first();

        if ($target === null) {
            return null;
        }

        return TriggerContexts::forTarget($target, $target->post, $target->channel, $flow->trigger_type);
    }

    /**
     * Made-up data in the trigger's shape: every variable has a value, so
     * templates read the way they will.
     */
    private static function sample(Flow $flow, string $key): TriggerContext
    {
        $config = $flow->trigger_config ?? [];
        $type = $flow->trigger_type;

        $channel = Channel::query()
            ->where('team_id', $flow->team_id)
            ->connected()
            ->when(($config['channel_ids'] ?? []) !== [], fn ($query) => $query->whereIn('id', (array) $config['channel_ids']))
            ->orderBy('position')
            ->first();

        $source = is_string($config['source_id'] ?? null)
            ? Source::query()->where('team_id', $flow->team_id)->find($config['source_id'])
            : null;

        $keyword = (string) (((array) ($config['keywords'] ?? []))[0] ?? 'price');
        $kind = (string) (((array) ($config['kinds'] ?? []))[0] ?? 'comment');
        $now = now()->toIso8601String();

        $values = [
            'item.title' => 'A sample item from your feed',
            'item.link' => 'https://example.com/a-sample-item',
            'item.summary' => 'This is what the summary of a new item looks like.',
            'item.author' => 'Sample Author',
            'item.published_at' => $now,
            'feed.name' => (string) ($source->title ?? $source->url ?? 'Your feed'),
            'post.text' => 'A sample post, to show what this flow does.',
            'post.url' => 'https://example.com/a-sample-post',
            'post.published_at' => $now,
            'channel.name' => (string) ($channel->name ?? 'Your channel'),
            'channel.platform' => (string) ($channel->platform ?? ''),
            'error.message' => 'The platform refused the post (sample).',
            'error.class' => 'platform_error',
            'message.text' => "Hi, what is the {$keyword}?",
            'message.author' => 'Sample Person',
            'message.kind' => $kind,
        ];

        $variables = array_intersect_key($values, $type->variables());

        return new TriggerContext(
            $type,
            $key,
            'Sample: '.match ($type) {
                TriggerType::SourceItemFound => 'a new item in your feed',
                TriggerType::PostPublished => 'a post that went out',
                TriggerType::PostFailed => 'a post that failed',
                TriggerType::MessageKeywordMatched => $kind === 'dm' ? 'a message with your keyword' : 'a comment with your keyword',
            },
            $variables,
            array_filter([
                'source_id' => $source?->id,
                'channel_id' => $channel?->id,
                'platform' => $channel?->platform,
                'text' => $variables['message.text'] ?? $variables['post.text'] ?? trim($values['item.title']."\n".$values['item.summary']),
                'kind' => $type === TriggerType::MessageKeywordMatched ? $kind : null,
                'has_image' => $type === TriggerType::SourceItemFound ? false : null,
                'error_class' => $type === TriggerType::PostFailed ? 'platform_error' : null,
            ], fn ($value) => $value !== null),
        );
    }

    /**
     * The same trigger under a key of its own, so a test never stands in
     * the way of the real run for the same event (one run per flow and key)
     * and never counts as an answer to the person it is about.
     */
    private static function rekey(TriggerContext $context, string $key): TriggerContext
    {
        return new TriggerContext(
            $context->type,
            $key,
            $context->summary,
            $context->variables,
            $context->facts,
            $context->refs,
            $context->chain,
            null,
        );
    }
}
