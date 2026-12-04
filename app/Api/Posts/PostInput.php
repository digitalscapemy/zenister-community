<?php

namespace App\Api\Posts;

use App\Api\ApiContext;
use App\Api\Input;
use App\Api\Problems\Problem;
use App\Api\PublicId;
use App\Http\Requests\Posts\SavePostRequest;
use App\Models\Channel;
use App\Models\Post;
use App\Posts\SeriesInput;
use App\Posts\SeriesRule;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;

/**
 * The body of `POST /posts`, `POST /posts/validate` and `PATCH /posts/{id}`
 * (docs/API.md E17, E18, E21), read strictly and turned into what
 * App\Actions\Posts\SavePost takes.
 *
 * Differences from the web composer's request, all from docs/API.md:
 * unknown fields are refused, IDs are public IDs, and every time must
 * carry a `Z` or an offset and lie in the future.
 */
final readonly class PostInput
{
    public const MODES = ['draft', 'now', 'at', 'queue'];

    private const MEDIA = ['*' => ['media_id' => true, 'alt_text' => true]];

    private const SHAPE = [
        'text' => true,
        'media' => self::MEDIA,
        'chain' => ['*' => ['text' => true, 'media' => self::MEDIA]],
        'targets' => ['*' => [
            'channel_id' => true,
            'text' => true,
            'media' => self::MEDIA,
            'scheduled_at' => true,
            'options' => Input::ANY,
            'post_type' => true,
        ]],
        'schedule' => ['mode' => true, 'at' => true],
        'repeat' => ['frequency' => true, 'interval' => true, 'weekdays' => true, 'ends' => ['type' => true, 'count' => true, 'at' => true]],
        'metadata' => Input::ANY,
    ];

    /**
     * @param  array<string, mixed>  $content  `text`, `media`, `chain` and `targets`, as SavePost takes them. Only the keys the client sent.
     * @param  string|null  $mode  `draft`, `now`, `at` or `queue`; null when a PATCH does not touch the schedule.
     * @param  list<string>  $channelOrder  The channels of `targets`, in the order sent.
     * @param  array<string, string>|null  $metadata
     * @param  array<string, mixed>|null  $repeat  The rule that makes the post repeat (docs/API.md section 4.9), as App\Posts\SeriesInput reads it.
     */
    private function __construct(
        public array $content,
        public ?string $mode,
        public ?CarbonImmutable $at,
        public array $channelOrder,
        public bool $hasMetadata,
        public ?array $metadata,
        public ?array $repeat = null,
    ) {}

    /**
     * @param  Post|null  $existing  The post a PATCH changes; null when creating.
     *
     * @throws Problem
     */
    public static function from(Request $request, ApiContext $context, ?Post $existing = null): self
    {
        $body = Input::body($request, self::SHAPE);

        if (array_key_exists('repeat', $body) && $existing !== null) {
            throw Problem::invalid('repeat', 'invalid_value', 'A post is made to repeat when it is created. Change the rule with PATCH /series/{series_id}.');
        }

        Validator::make($body, self::rules($existing === null))->validate();

        $mode = isset($body['schedule']) ? (string) $body['schedule']['mode'] : null;

        // A series runs on a wall clock time, which only mode "at" gives it.
        if (isset($body['repeat']) && $mode !== 'at') {
            throw Problem::invalid('repeat', 'invalid_value', 'A post can only repeat with schedule mode "at".');
        }
        $at = self::time($body, $mode);

        $content = array_intersect_key($body, array_flip(['text', 'chain']));

        if (array_key_exists('media', $body)) {
            $content['media'] = self::media($body['media'], 'media');
        }

        if (array_key_exists('chain', $body)) {
            $content['chain'] = [];

            foreach (array_values($body['chain']) as $index => $part) {
                $content['chain'][] = [
                    'text' => $part['text'] ?? '',
                    'media' => self::media($part['media'] ?? [], "chain[{$index}].media"),
                ];
            }
        }

        $channelOrder = [];

        if (array_key_exists('targets', $body)) {
            $content['targets'] = self::targets(array_values($body['targets']), $context, $existing, $mode);
            $channelOrder = array_column($content['targets'], 'channel_id');
        }

        if ($existing === null && $mode !== 'draft' && ($content['targets'] ?? []) === []) {
            throw Problem::invalid('targets', 'required', 'Pick at least one channel, or save the post as a draft.');
        }

        return new self(
            $content,
            $mode,
            $at,
            $channelOrder,
            array_key_exists('metadata', $body),
            self::metadata($body['metadata'] ?? null),
            isset($body['repeat']) && is_array($body['repeat']) ? $body['repeat'] : null,
        );
    }

    /**
     * @return array<string, mixed>
     */
    private static function rules(bool $creating): array
    {
        $media = fn (string $key) => [
            $key => ['sometimes', 'array', 'max:'.SavePostRequest::MAX_MEDIA],
            "{$key}.*" => ['array'],
            "{$key}.*.media_id" => ['required', 'string'],
            "{$key}.*.alt_text" => ['nullable', 'string', 'max:2000'],
        ];

        return [
            'text' => ['sometimes', 'nullable', 'string', 'max:'.SavePostRequest::MAX_TEXT],
            ...$media('media'),

            'chain' => ['sometimes', 'array', 'max:'.Post::MAX_CHAIN_PARTS],
            'chain.*' => ['array'],
            'chain.*.text' => ['nullable', 'string', 'max:'.SavePostRequest::MAX_TEXT],
            ...$media('chain.*.media'),

            'targets' => ['sometimes', 'array', 'max:50'],
            'targets.*' => ['array'],
            'targets.*.channel_id' => ['required', 'string', 'distinct'],
            'targets.*.text' => ['nullable', 'string', 'max:'.SavePostRequest::MAX_TEXT],
            'targets.*.media' => ['nullable', 'array', 'max:'.SavePostRequest::MAX_MEDIA],
            'targets.*.media.*' => ['array'],
            'targets.*.media.*.media_id' => ['required', 'string'],
            'targets.*.media.*.alt_text' => ['nullable', 'string', 'max:2000'],
            'targets.*.options' => ['nullable', 'array'],
            'targets.*.post_type' => ['nullable', 'string', 'max:50'],
            'targets.*.scheduled_at' => ['nullable', 'string'],

            'schedule' => [$creating ? 'required' : 'sometimes', 'array'],
            'schedule.mode' => ['required_with:schedule', 'string', 'in:'.implode(',', self::MODES)],
            'schedule.at' => ['nullable', 'string'],

            'metadata' => ['sometimes', 'nullable', 'array', 'max:20'],

            'repeat' => ['sometimes', 'nullable', 'array'],
            ...($creating ? SeriesInput::rules('repeat.', false) : []),
            'repeat.frequency' => ['required_with:repeat', Rule::in(SeriesRule::FREQUENCIES)],
        ];
    }

    /**
     * `schedule.at`: needed for mode `at`, and only there.
     *
     * @param  array<string, mixed>  $body
     */
    private static function time(array $body, ?string $mode): ?CarbonImmutable
    {
        $at = $body['schedule']['at'] ?? null;

        if ($mode !== 'at') {
            if ($at !== null) {
                throw Problem::invalid('schedule.at', 'invalid_value', 'Only send a time with mode "at".');
            }

            return null;
        }

        if ($at === null) {
            throw Problem::invalid('schedule.at', 'required', 'Mode "at" needs a time.');
        }

        return self::future('schedule.at', $at);
    }

    private static function future(string $field, mixed $value): CarbonImmutable
    {
        $time = Input::timestamp($field, $value);

        // A past time is refused, never published at once in silence. To publish now, use mode "now".
        if ($time->isBefore(now()->subMinute())) {
            throw Problem::invalid($field, 'in_the_past', 'Must be in the future.');
        }

        return $time;
    }

    /**
     * @param  list<array<string, mixed>>  $rows
     * @return list<array<string, mixed>>
     */
    private static function targets(array $rows, ApiContext $context, ?Post $existing, ?string $mode): array
    {
        $ids = [];

        foreach ($rows as $index => $row) {
            $ids[$index] = PublicId::uuid(PublicId::CHANNEL, $row['channel_id'])
                ?? throw Problem::invalid("targets[{$index}].channel_id", 'unknown_reference', 'Channel does not exist in this workspace.');
        }

        $channels = Channel::query()
            ->where('team_id', $context->team->id)
            ->connected()
            ->whereIn('id', $ids)
            ->pluck('id')
            ->all();

        // A PATCH that does not name a kind of post keeps the one the target has.
        $types = $existing === null ? [] : $existing->targets()->pluck('post_type', 'channel_id')->all();
        $kept = $existing === null ? [] : $existing->targets()->pluck('channel_id')->all();

        $targets = [];

        foreach ($rows as $index => $row) {
            // A channel that was disconnected stays on the post it is already on.
            if (! in_array($ids[$index], $channels, true) && ! in_array($ids[$index], $kept, true)) {
                throw Problem::invalid("targets[{$index}].channel_id", 'unknown_reference', 'Channel does not exist in this workspace.');
            }

            $target = [
                'channel_id' => $ids[$index],
                'text' => $row['text'] ?? null,
                'options' => $row['options'] ?? null,
                'post_type' => $row['post_type'] ?? ($types[$ids[$index]] ?? null),
            ];

            if (array_key_exists('media', $row)) {
                $target['media'] = $row['media'] === null ? null : self::media($row['media'], "targets[{$index}].media");
            }

            if (($row['scheduled_at'] ?? null) !== null) {
                if ($mode !== null && $mode !== 'at') {
                    throw Problem::invalid("targets[{$index}].scheduled_at", 'invalid_value', 'A channel can only have its own time with mode "at".');
                }

                $target['scheduled_at'] = self::future("targets[{$index}].scheduled_at", $row['scheduled_at'])->toIso8601String();
            }

            $targets[] = $target;
        }

        return $targets;
    }

    /**
     * @return list<array{media_id: string, alt_text: string|null}>
     */
    private static function media(mixed $items, string $field): array
    {
        $media = [];

        foreach (array_values((array) $items) as $index => $item) {
            $media[] = [
                'media_id' => PublicId::uuid(PublicId::MEDIA, $item['media_id'] ?? null)
                    ?? throw Problem::invalid("{$field}[{$index}].media_id", 'unknown_reference', 'Media does not exist in this workspace.'),
                'alt_text' => $item['alt_text'] ?? null,
            ];
        }

        return $media;
    }

    /**
     * Up to 20 string keys with string values of at most 500 characters
     * (docs/API.md section 3.1).
     *
     * @return array<string, string>|null
     */
    private static function metadata(mixed $metadata): ?array
    {
        if (! is_array($metadata) || $metadata === []) {
            return null;
        }

        $clean = [];

        foreach ($metadata as $key => $value) {
            if (! is_string($key) || strlen($key) > 40) {
                throw Problem::invalid('metadata', 'invalid_value', 'Metadata keys are strings of at most 40 characters.');
            }

            if (! is_string($value)) {
                throw Problem::invalid("metadata.{$key}", 'invalid_type', 'Metadata values are strings.');
            }

            if (mb_strlen($value) > 500) {
                throw Problem::invalid("metadata.{$key}", 'too_long', 'Metadata values can be at most 500 characters.');
            }

            $clean[$key] = $value;
        }

        return $clean;
    }
}
