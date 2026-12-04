<?php

namespace App\Flows;

use App\Connectors\Runtime\ConnectorRegistry;
use App\Models\Channel;
use App\Models\Source;
use App\Models\Team;
use App\Support\SafeHttp;
use App\Support\UnsafeUrlException;
use Carbon\CarbonImmutable;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;
use Throwable;

/**
 * Checks what a member built in the flow builder and returns it in the
 * shape that is stored: only known keys, IDs that belong to the workspace,
 * and only actions that fit the trigger (the product spec section 5.3).
 *
 * Error keys follow the input: `trigger.source_id`, `conditions.0.value`,
 * `actions.1.config.text_template`.
 */
class FlowRules
{
    public const MAX_TEXT = 5000;

    public const MAX_KEYWORDS = 20;

    /** A "wait first" or an offset of at most 30 days, in minutes. */
    public const MAX_DELAY_MINUTES = 43200;

    public const NOTIFY_AUDIENCES = ['creator', 'admins', 'everyone'];

    public const NOTIFY_CHANNELS = ['in_app', 'email'];

    /** @var array<string, list<string>> */
    private array $errors = [];

    /** @var array<string, bool>|null */
    private ?array $channelIds = null;

    public function __construct(private ConnectorRegistry $registry) {}

    /**
     * @param  array<string, mixed>  $input  `{name, trigger: {type, config}, conditions: [], actions: []}`
     * @return array{name: string, trigger_type: TriggerType, trigger_config: array<string, mixed>, conditions: list<array<string, mixed>>, actions: list<array<string, mixed>>}
     *
     * @throws ValidationException
     */
    public function validate(Team $team, array $input): array
    {
        $this->errors = [];
        $this->channelIds = null;

        $name = trim((string) (is_scalar($input['name'] ?? null) ? $input['name'] : ''));

        if ($name === '') {
            $this->fail('name', 'Give the flow a name.');
        } elseif (mb_strlen($name) > 120) {
            $this->fail('name', 'Keep the name under 120 characters.');
        }

        $trigger = TriggerType::tryFrom((string) (is_scalar($input['trigger']['type'] ?? null) ? $input['trigger']['type'] : ''));

        if ($trigger === null) {
            throw ValidationException::withMessages([...$this->errors, 'trigger.type' => ['Choose what sets the flow off.']]);
        }

        $triggerConfig = $this->trigger($team, $trigger, (array) ($input['trigger']['config'] ?? []));

        $conditions = [];
        $rows = array_values(array_filter((array) ($input['conditions'] ?? []), 'is_array'));

        if (count($rows) > (int) config('flows.max_conditions')) {
            $this->fail('conditions', 'A flow can have at most '.config('flows.max_conditions').' conditions.');
        }

        foreach ($rows as $index => $row) {
            $condition = $this->condition($team, $trigger, $row, "conditions.{$index}");

            if ($condition !== null) {
                $conditions[] = $condition;
            }
        }

        $actions = [];
        $rows = array_values(array_filter((array) ($input['actions'] ?? []), 'is_array'));

        if ($rows === []) {
            $this->fail('actions', 'Add at least one action.');
        } elseif (count($rows) > (int) config('flows.max_actions')) {
            $this->fail('actions', 'A flow can have at most '.config('flows.max_actions').' actions.');
        }

        foreach ($rows as $index => $row) {
            $action = $this->action($team, $trigger, $row, "actions.{$index}");

            if ($action !== null) {
                $actions[] = $action;
            }
        }

        $this->throwIfFailed();

        return [
            'name' => $name,
            'trigger_type' => $trigger,
            'trigger_config' => $triggerConfig,
            'conditions' => $conditions,
            'actions' => $actions,
        ];
    }

    /**
     * @param  array<string, mixed>  $config
     * @return array<string, mixed>
     */
    private function trigger(Team $team, TriggerType $trigger, array $config): array
    {
        switch ($trigger) {
            case TriggerType::SourceItemFound:
                $id = $config['source_id'] ?? null;

                if (! is_string($id) || ! Str::isUuid($id) || ! Source::query()->where('team_id', $team->id)->whereKey($id)->exists()) {
                    $this->fail('trigger.source_id', 'Choose a feed.');

                    return [];
                }

                return ['source_id' => $id];

            case TriggerType::PostPublished:
            case TriggerType::PostFailed:
                return ['channel_ids' => $this->channels($team, $config['channel_ids'] ?? [], 'trigger.channel_ids')];

            case TriggerType::MessageKeywordMatched:
                $keywords = [];

                foreach ((array) ($config['keywords'] ?? []) as $keyword) {
                    $keyword = is_scalar($keyword) ? Str::limit(trim((string) $keyword), 80, '') : '';

                    if ($keyword !== '' && ! in_array(Str::lower($keyword), array_map([Str::class, 'lower'], $keywords), true)) {
                        $keywords[] = $keyword;
                    }
                }

                if ($keywords === []) {
                    $this->fail('trigger.keywords', 'Add at least one keyword.');
                } elseif (count($keywords) > self::MAX_KEYWORDS) {
                    $this->fail('trigger.keywords', 'Use at most '.self::MAX_KEYWORDS.' keywords.');
                }

                $kinds = array_values(array_intersect(['comment', 'dm'], (array) ($config['kinds'] ?? ['comment', 'dm'])));

                if ($kinds === []) {
                    $this->fail('trigger.kinds', 'Choose comments, direct messages, or both.');
                }

                return [
                    'channel_ids' => $this->channels($team, $config['channel_ids'] ?? [], 'trigger.channel_ids'),
                    'kinds' => $kinds,
                    'keywords' => $keywords,
                    'match' => ($config['match'] ?? 'any') === 'all' ? 'all' : 'any',
                ];
        }
    }

    /**
     * @param  array<string, mixed>  $row
     * @return array<string, mixed>|null
     */
    private function condition(Team $team, TriggerType $trigger, array $row, string $key): ?array
    {
        $type = is_string($row['type'] ?? null) ? $row['type'] : '';

        if (! in_array($type, Conditions::TYPES, true)) {
            $this->fail("{$key}.type", 'Choose what to check.');

            return null;
        }

        if (! Conditions::worksWith($type, $trigger)) {
            $this->fail("{$key}.type", 'This condition does not fit what sets the flow off.');

            return null;
        }

        $operators = Conditions::operators($type);
        $operator = in_array($row['operator'] ?? null, $operators, true) ? $row['operator'] : $operators[0];
        $value = $row['value'] ?? null;

        switch ($type) {
            case 'channel':
                $value = $this->channels($team, $value, "{$key}.value");

                if ($value === []) {
                    $this->fail("{$key}.value", 'Choose at least one channel.');
                }

                break;

            case 'platform':
                $value = array_values(array_unique(array_filter((array) $value, fn ($platform) => is_string($platform) && $this->registry->has($platform))));

                if ($value === []) {
                    $this->fail("{$key}.value", 'Choose at least one platform.');
                }

                break;

            case 'text':
            case 'item_field':
                $value = is_scalar($value) ? trim((string) $value) : '';

                if ($value === '') {
                    $this->fail("{$key}.value", 'Type the text to look for.');
                } elseif (mb_strlen($value) > 200) {
                    $this->fail("{$key}.value", 'Keep it under 200 characters.');
                }

                break;

            case 'has_image':
                $value = filter_var($value, FILTER_VALIDATE_BOOLEAN);

                break;

            case 'time':
                $value = $this->window((array) $value, "{$key}.value");

                break;
        }

        $condition = ['type' => $type, 'operator' => $operator, 'value' => $value];

        if ($type === 'item_field') {
            if (! in_array($row['field'] ?? null, Conditions::ITEM_FIELDS, true)) {
                $this->fail("{$key}.field", 'Choose a field of the item.');
            }

            $condition['field'] = $row['field'] ?? null;
        }

        return $condition;
    }

    /**
     * @param  array<string, mixed>  $value
     * @return array{days: list<int>, from: string, to: string}
     */
    private function window(array $value, string $key): array
    {
        $days = array_values(array_unique(array_filter(
            array_map(fn ($day) => is_numeric($day) ? (int) $day : 0, (array) ($value['days'] ?? [])),
            fn (int $day) => $day >= 1 && $day <= 7,
        )));
        sort($days);

        $from = is_string($value['from'] ?? null) ? $value['from'] : '00:00';
        $to = is_string($value['to'] ?? null) ? $value['to'] : '23:59';

        foreach ([$from, $to] as $time) {
            if (preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', $time) !== 1) {
                $this->fail($key, 'Enter times like 09:00.');
            }
        }

        if ($days === []) {
            $this->fail($key, 'Choose at least one day.');
        }

        return ['days' => $days, 'from' => $from, 'to' => $to];
    }

    /**
     * @param  array<string, mixed>  $row
     * @return array<string, mixed>|null
     */
    private function action(Team $team, TriggerType $trigger, array $row, string $key): ?array
    {
        $type = ActionType::tryFrom(is_string($row['type'] ?? null) ? $row['type'] : '');

        if ($type === null) {
            $this->fail("{$key}.type", 'Choose what the flow does.');

            return null;
        }

        if (! $type->worksWith($trigger)) {
            $this->fail("{$key}.type", "\"{$type->label()}\" cannot be used with \"{$trigger->label()}\".");

            return null;
        }

        $input = (array) ($row['config'] ?? []);
        $config = [];
        $field = "{$key}.config";

        switch ($type) {
            case ActionType::CreatePost:
                $mode = in_array($input['mode'] ?? null, ['draft', 'queue', 'offset'], true) ? $input['mode'] : 'draft';
                $config = [
                    'mode' => $mode,
                    'channel_ids' => $this->channels($team, $input['channel_ids'] ?? [], "{$field}.channel_ids"),
                    'text_template' => $this->text($input['text_template'] ?? null, "{$field}.text_template", 'Write what the post says.'),
                    'include_image' => filter_var($input['include_image'] ?? false, FILTER_VALIDATE_BOOLEAN),
                ];

                if ($config['channel_ids'] === []) {
                    $this->fail("{$field}.channel_ids", 'Choose at least one channel.');
                }

                if ($mode === 'offset') {
                    $config['offset_minutes'] = $this->integer($input['offset_minutes'] ?? null, 1, self::MAX_DELAY_MINUTES, "{$field}.offset_minutes", 'Enter how many minutes later, from 1 minute to 30 days.');
                }

                break;

            case ActionType::AddFirstComment:
            case ActionType::ReplyComment:
            case ActionType::SendDm:
                $config = ['text' => $this->text($input['text'] ?? null, "{$field}.text", 'Write the text to send.', 2000)];

                break;

            case ActionType::RepostAfter:
                $config = ['hours' => $this->integer($input['hours'] ?? null, 1, 168, "{$field}.hours", 'Enter a number of hours from 1 to 168.')];

                break;

            case ActionType::DeleteAfter:
                if (array_key_exists('at', $input) && ! isset($input['hours'])) {
                    try {
                        $at = is_string($input['at']) ? trim($input['at']) : '';
                        $config = ['at' => $at === '' ? throw new InvalidArgumentException : CarbonImmutable::parse($at)->utc()->toIso8601String()];
                    } catch (Throwable) {
                        $this->fail("{$field}.at", 'Pick a date and a time.');
                    }
                } else {
                    $config = ['hours' => $this->integer($input['hours'] ?? null, 1, 8760, "{$field}.hours", 'Enter a number of hours from 1 to 8760, or pick a date.')];
                }

                break;

            case ActionType::SendWebhook:
                $url = is_string($input['url'] ?? null) ? trim($input['url']) : '';

                try {
                    SafeHttp::inspect($url);
                } catch (UnsafeUrlException $e) {
                    $this->fail("{$field}.url", $e->getMessage());
                }

                if (strlen($url) > 2000) {
                    $this->fail("{$field}.url", 'That address is too long.');
                }

                $config = ['url' => $url];

                break;

            case ActionType::Notify:
                $channels = array_values(array_intersect(self::NOTIFY_CHANNELS, (array) ($input['channels'] ?? self::NOTIFY_CHANNELS)));

                if ($channels === []) {
                    $this->fail("{$field}.channels", 'Choose in the app, by email, or both.');
                }

                $config = [
                    'audience' => in_array($input['audience'] ?? null, self::NOTIFY_AUDIENCES, true) ? $input['audience'] : 'creator',
                    'channels' => $channels,
                    'message' => $this->text($input['message'] ?? null, "{$field}.message", 'Write the message.', 1000),
                ];

                break;
        }

        $delay = $row['delay_minutes'] ?? 0;

        if ($delay !== '' && $delay !== 0 && $delay !== '0') {
            $delay = $this->integer($delay, 0, self::MAX_DELAY_MINUTES, "{$key}.delay_minutes", 'Wait at most 30 days.');
        } else {
            $delay = 0;
        }

        return ['type' => $type->value, 'config' => $config, 'delay_minutes' => $delay];
    }

    /**
     * The connected channels of the workspace among the given IDs.
     *
     * @return list<string>
     */
    private function channels(Team $team, mixed $ids, string $key): array
    {
        $this->channelIds ??= Channel::query()
            ->where('team_id', $team->id)
            ->connected()
            ->pluck('id')
            ->mapWithKeys(fn (string $id) => [$id => true])
            ->all();

        $wanted = array_values(array_unique(array_filter((array) $ids, 'is_string')));
        $known = array_values(array_filter($wanted, fn (string $id) => isset($this->channelIds[$id])));

        if (count($known) !== count($wanted)) {
            $this->fail($key, 'One of the channels is no longer connected to this workspace.');
        }

        return $known;
    }

    private function text(mixed $value, string $key, string $required, int $max = self::MAX_TEXT): string
    {
        $text = is_scalar($value) ? trim((string) $value) : '';

        if ($text === '') {
            $this->fail($key, $required);
        } elseif (mb_strlen($text) > $max) {
            $this->fail($key, "Keep it under {$max} characters.");
        }

        return $text;
    }

    private function integer(mixed $value, int $min, int $max, string $key, string $message): int
    {
        if (! is_numeric($value) || (int) $value != $value || (int) $value < $min || (int) $value > $max) {
            $this->fail($key, $message);

            return $min;
        }

        return (int) $value;
    }

    private function fail(string $key, string $message): void
    {
        $this->errors[$key] ??= [$message];
    }

    private function throwIfFailed(): void
    {
        if ($this->errors !== []) {
            throw ValidationException::withMessages($this->errors);
        }
    }
}
