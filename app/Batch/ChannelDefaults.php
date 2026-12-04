<?php

namespace App\Batch;

use App\Connectors\Manifest\OptionField;
use App\Connectors\Runtime\ConnectorRegistry;
use App\Models\Channel;
use App\Models\Team;

/**
 * The "defaults for this import": what every row of a batch uses for a
 * channel's platform options, so a Pin has its board and a video its
 * privacy without a column for each. Kept on the batch as
 * `defaults.channel_options`:
 *
 *   { "<channel id>": { "post_type": "short" | null, "options": { "board_id": "901", "privacy": "public" } } }
 *
 * A row's own `post_type`, `title` and `link` win over these. Only options
 * the channel's platform really has are kept (its connector's manifest);
 * whether their values are good is the preflight's call, as in the composer.
 */
final class ChannelDefaults
{
    public const MAX_TEXT = 5000;

    public const MAX_TAGS = 50;

    public function __construct(private ConnectorRegistry $registry) {}

    /**
     * Tidy what the Batch screen sent.
     *
     * @return array<string, array{post_type: string|null, options: array<string, mixed>}> By channel ID; channels without anything set are left out.
     */
    public function clean(Team $team, mixed $input): array
    {
        if (! is_array($input)) {
            return [];
        }

        $ids = array_values(array_filter(array_keys($input), fn ($id) => is_string($id) && RowData::isMediaId($id)));

        if ($ids === []) {
            return [];
        }

        $channels = Channel::query()->where('team_id', $team->id)->connected()->whereIn('id', $ids)->get();
        $clean = [];

        foreach ($channels as $channel) {
            $given = $input[$channel->id];

            if (! is_array($given) || ! $this->registry->has($channel->platform)) {
                continue;
            }

            $manifest = $this->registry->get($channel->platform)->manifest();
            $type = is_string($given['post_type'] ?? null) && $manifest->postType($given['post_type']) !== null ? $given['post_type'] : null;
            $options = [];

            foreach ($manifest->options as $field) {
                $value = self::value($field, ((array) ($given['options'] ?? []))[$field->name] ?? null);

                if ($value !== null) {
                    $options[$field->name] = $value;
                }
            }

            if ($type !== null || $options !== []) {
                $clean[$channel->id] = ['post_type' => $type, 'options' => $options];
            }
        }

        return $clean;
    }

    /**
     * What is kept on a batch, in the shape above.
     *
     * @param  array<string, mixed>|null  $defaults  `batch_imports.defaults`
     * @return array<string, array{post_type: string|null, options: array<string, mixed>}>
     */
    public static function of(?array $defaults): array
    {
        $kept = [];

        foreach ((array) ($defaults['channel_options'] ?? []) as $channelId => $entry) {
            if (is_string($channelId) && is_array($entry)) {
                $kept[$channelId] = [
                    'post_type' => is_string($entry['post_type'] ?? null) ? $entry['post_type'] : null,
                    'options' => (array) ($entry['options'] ?? []),
                ];
            }
        }

        return $kept;
    }

    /**
     * One option's value in the type its field stores, or null when it is not set.
     */
    private static function value(OptionField $field, mixed $value): mixed
    {
        if ($value === null || $value === '' || $value === []) {
            return null;
        }

        if ($field->type === OptionField::BOOLEAN) {
            return filter_var($value, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE);
        }

        if ($field->type === OptionField::TAGS) {
            $tags = [];

            foreach (is_array($value) ? $value : [] as $tag) {
                if (is_string($tag) && trim($tag) !== '') {
                    $tags[] = mb_substr(trim($tag), 0, 200);
                }
            }

            $tags = array_slice(array_values(array_unique($tags)), 0, self::MAX_TAGS);

            return $tags === [] ? null : $tags;
        }

        if ($field->type === OptionField::NUMBER) {
            return is_numeric($value) ? $value + 0 : null;
        }

        if (! is_string($value) && ! is_int($value) && ! is_float($value)) {
            return null;
        }

        $text = mb_substr(trim((string) $value), 0, self::MAX_TEXT);

        return $text === '' ? null : $text;
    }
}
