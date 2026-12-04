<?php

namespace App\Flows;

use App\Models\Team;
use App\Posts\ScheduleTime;
use Carbon\CarbonImmutable;
use Illuminate\Support\Str;

/**
 * The "Only if" part of a flow: every condition must hold. Each one is
 * `{type, operator, value}` plus `field` for a feed item field.
 *
 *   channel     in | not_in             list of channel IDs
 *   platform    in | not_in             list of platforms
 *   text        contains | not_contains text (ignores case)
 *   item_field  contains | not_contains | equals | starts_with, on title, summary, author or link
 *   has_image   is                      true | false
 *   time        within                  {days: [1..7] (Monday = 1), from: "09:00", to: "17:00"} in the workspace's timezone
 */
final class Conditions
{
    public const TYPES = ['channel', 'platform', 'text', 'item_field', 'has_image', 'time'];

    public const ITEM_FIELDS = ['title', 'summary', 'author', 'link'];

    /**
     * The operators of each type; the first is the default.
     *
     * @return list<string>
     */
    public static function operators(string $type): array
    {
        return match ($type) {
            'channel', 'platform' => ['in', 'not_in'],
            'text' => ['contains', 'not_contains'],
            'item_field' => ['contains', 'not_contains', 'equals', 'starts_with'],
            'has_image' => ['is'],
            'time' => ['within'],
            default => [],
        };
    }

    /**
     * Whether a type of condition makes sense for a trigger.
     */
    public static function worksWith(string $type, TriggerType $trigger): bool
    {
        return match ($type) {
            'channel', 'platform' => $trigger->hasChannel(),
            'item_field', 'has_image' => $trigger === TriggerType::SourceItemFound,
            'text', 'time' => true,
            default => false,
        };
    }

    /**
     * Null when every condition holds, else a sentence naming the first
     * one that does not.
     *
     * @param  list<array<string, mixed>>  $conditions
     */
    public static function firstFailure(array $conditions, TriggerContext $context, Team $team, ?CarbonImmutable $now = null): ?string
    {
        foreach ($conditions as $condition) {
            if (! self::holds($condition, $context, $team, $now ?? CarbonImmutable::now())) {
                return 'The condition "'.self::describe($condition).'" was not met.';
            }
        }

        return null;
    }

    /**
     * @param  array<string, mixed>  $condition
     */
    public static function holds(array $condition, TriggerContext $context, Team $team, CarbonImmutable $now): bool
    {
        $operator = (string) ($condition['operator'] ?? '');
        $value = $condition['value'] ?? null;

        switch ($condition['type'] ?? null) {
            case 'channel':
            case 'platform':
                $actual = $context->fact($condition['type'] === 'channel' ? 'channel_id' : 'platform');
                $listed = in_array($actual, (array) $value, true);

                return $operator === 'not_in' ? ! $listed : $listed;

            case 'text':
                return self::compare((string) $context->fact('text'), $operator, (string) $value);

            case 'item_field':
                return self::compare($context->variables['item.'.($condition['field'] ?? '')] ?? '', $operator, (string) $value);

            case 'has_image':
                return (bool) $context->fact('has_image') === (bool) $value;

            case 'time':
                return self::withinWindow((array) $value, $now->setTimezone(ScheduleTime::zone($team)));
        }

        // A condition this version does not know never lets a flow through.
        return false;
    }

    /**
     * A condition in a few words, for the run log.
     *
     * @param  array<string, mixed>  $condition
     */
    public static function describe(array $condition): string
    {
        $operator = str_replace('_', ' ', (string) ($condition['operator'] ?? ''));
        $value = $condition['value'] ?? null;

        return match ($condition['type'] ?? null) {
            'channel' => 'channel '.($operator === 'in' ? 'is one of the chosen' : 'is not one of the chosen'),
            'platform' => 'platform '.($operator === 'in' ? 'is ' : 'is not ').implode(', ', (array) $value),
            'text' => "text {$operator} \"{$value}\"",
            'item_field' => ($condition['field'] ?? 'field')." {$operator} \"{$value}\"",
            'has_image' => $value ? 'item has an image' : 'item has no image',
            'time' => 'time is within the chosen hours',
            default => 'unknown condition',
        };
    }

    private static function compare(string $actual, string $operator, string $expected): bool
    {
        $actual = Str::lower($actual);
        $expected = Str::lower(trim($expected));

        return match ($operator) {
            'contains' => $expected !== '' && str_contains($actual, $expected),
            'not_contains' => $expected === '' || ! str_contains($actual, $expected),
            'equals' => trim($actual) === $expected,
            'starts_with' => $expected !== '' && str_starts_with(trim($actual), $expected),
            default => false,
        };
    }

    /**
     * @param  array<string, mixed>  $window
     */
    private static function withinWindow(array $window, CarbonImmutable $now): bool
    {
        $days = array_map('intval', (array) ($window['days'] ?? []));

        if ($days !== [] && ! in_array($now->dayOfWeekIso, $days, true)) {
            return false;
        }

        $from = (string) ($window['from'] ?? '00:00');
        $to = (string) ($window['to'] ?? '23:59');
        $time = $now->format('H:i');

        // A window that ends before it starts runs over midnight.
        return $from <= $to ? ($time >= $from && $time <= $to) : ($time >= $from || $time <= $to);
    }
}
