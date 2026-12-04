<?php

namespace App\Batch;

/**
 * The shape of one batch row as it is stored, shown and edited:
 *
 *   text                string
 *   date                string   as typed; "2026-12-01" once it reads as a day
 *   time                string   as typed; "09:00" once it reads as a time
 *   channel_ids         list     channels of the workspace; empty = the batch's default channels
 *   unmatched_channels  list     names from an import that matched no channel
 *   media               list     media IDs and https links, in order
 *   post_type           string   empty = each channel's usual kind of post
 *   title, link         string   for the channels that take them
 *
 * Nothing is refused here: whatever is wrong with a row is said by
 * RowChecker, next to the row.
 */
final class RowData
{
    public const MAX_TEXT = 100_000;

    public const MAX_MEDIA = 20;

    private const UUID = '/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i';

    /**
     * An empty row.
     *
     * @return array<string, mixed>
     */
    public static function blank(): array
    {
        return [
            'text' => '',
            'date' => '',
            'time' => '',
            'channel_ids' => [],
            'unmatched_channels' => [],
            'media' => [],
            'post_type' => '',
            'title' => '',
            'link' => '',
        ];
    }

    /**
     * A stored row with `$changes` applied. Keys that are absent stay as
     * they are. Picking channels by hand clears what an import could not match.
     *
     * @param  array<string, mixed>  $data
     * @param  array<string, mixed>  $changes
     * @return array<string, mixed>
     */
    public static function merge(array $data, array $changes): array
    {
        $data = [...self::blank(), ...array_intersect_key($data, self::blank())];

        foreach (['text', 'date', 'time', 'post_type', 'title', 'link'] as $key) {
            if (array_key_exists($key, $changes)) {
                $data[$key] = self::string($changes[$key], $key === 'text' ? self::MAX_TEXT : 2000);
            }
        }

        if (array_key_exists('date', $changes) || array_key_exists('time', $changes)) {
            $data['date'] = BatchTime::date($data['date']) ?? $data['date'];
            $data['time'] = BatchTime::time($data['time']) ?? $data['time'];
        }

        if (array_key_exists('channel_ids', $changes)) {
            $data['channel_ids'] = self::uuids($changes['channel_ids']);
            $data['unmatched_channels'] = [];
        }

        if (array_key_exists('unmatched_channels', $changes)) {
            $data['unmatched_channels'] = array_slice(self::strings($changes['unmatched_channels']), 0, 20);
        }

        if (array_key_exists('media', $changes)) {
            $data['media'] = array_slice(self::strings($changes['media']), 0, self::MAX_MEDIA + 1);
        }

        $data['post_type'] = mb_strtolower($data['post_type']);

        return $data;
    }

    /**
     * A row of an import (field => cell, from BatchCsv) as row data.
     *
     * @param  array<string, string>  $cells
     * @return array<string, mixed>
     */
    public static function fromCells(array $cells, ChannelMatcher $channels): array
    {
        $date = $cells['date'] ?? '';
        $time = $cells['time'] ?? '';

        if (isset($cells['scheduled_at'])) {
            [$date, $time] = BatchTime::split($cells['scheduled_at']);
        }

        $matched = $channels->match($cells['channels'] ?? '');

        return self::merge(self::blank(), [
            'text' => $cells['text'] ?? '',
            'date' => $date,
            'time' => $time,
            'channel_ids' => $matched['ids'],
            'unmatched_channels' => $matched['unmatched'],
            'media' => [...self::tokens($cells['media'] ?? ''), ...self::tokens($cells['media_ids'] ?? '')],
            'post_type' => $cells['post_type'] ?? '',
            'title' => $cells['title'] ?? '',
            'link' => $cells['link'] ?? '',
        ]);
    }

    /**
     * Whether a media entry is a file of the library (true) or a link (false).
     */
    public static function isMediaId(string $entry): bool
    {
        return preg_match(self::UUID, $entry) === 1;
    }

    /**
     * Whether nothing has been typed into the row yet.
     *
     * @param  array<string, mixed>  $data
     */
    public static function isBlank(array $data): bool
    {
        $data = [...self::blank(), ...$data];

        return $data['text'] === '' && $data['date'] === '' && $data['time'] === '' && $data['media'] === []
            && $data['channel_ids'] === [] && $data['unmatched_channels'] === [] && $data['title'] === '' && $data['link'] === '';
    }

    /**
     * The entries of a media cell: separated by |, ; or white space.
     *
     * @return list<string>
     */
    public static function tokens(string $cell): array
    {
        return array_values(array_filter(preg_split('/[|;\s]+/', trim($cell)) ?: [], fn (string $token) => $token !== ''));
    }

    private static function string(mixed $value, int $max): string
    {
        if (! is_string($value) && ! is_int($value) && ! is_float($value)) {
            return '';
        }

        return mb_substr(trim(str_replace(["\r\n", "\r"], "\n", (string) $value)), 0, $max);
    }

    /**
     * @return list<string>
     */
    private static function strings(mixed $value): array
    {
        $strings = [];

        foreach (is_array($value) ? $value : [] as $item) {
            if (is_string($item) && trim($item) !== '') {
                $strings[] = mb_substr(trim($item), 0, 2000);
            }
        }

        return array_values(array_unique($strings));
    }

    /**
     * @return list<string>
     */
    private static function uuids(mixed $value): array
    {
        return array_slice(array_values(array_filter(self::strings($value), self::isMediaId(...))), 0, 50);
    }
}
