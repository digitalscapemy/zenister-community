<?php

namespace App\Batch;

use App\Models\Channel;

/**
 * Finds the channels a cell of an import names. A channel can be written as
 * its ID, its handle (with or without @), its name, or its platform when
 * the workspace has only one channel there ("instagram"), and
 * "platform:handle" when a name exists on two platforms. Several channels
 * are separated by | or ; (a comma also works when the pieces match).
 */
final class ChannelMatcher
{
    /** @var array<string, list<string>> lookup key => channel IDs */
    private array $index = [];

    /**
     * @param  iterable<Channel>  $channels  The connected channels of one workspace.
     */
    public function __construct(iterable $channels)
    {
        foreach ($channels as $channel) {
            $keys = [
                mb_strtolower($channel->id),
                self::key((string) $channel->name),
                self::key($channel->platform),
                self::key($channel->platform.':'.$channel->name),
            ];

            if (is_string($channel->handle) && $channel->handle !== '') {
                $keys[] = self::key($channel->handle);
                $keys[] = self::key($channel->platform.':'.$channel->handle);
            }

            foreach (array_unique(array_filter($keys)) as $key) {
                $this->index[$key][] = $channel->id;
            }
        }
    }

    /**
     * @return array{ids: list<string>, unmatched: list<string>} `unmatched` holds the names that fit no channel, or more than one.
     */
    public function match(string $cell): array
    {
        $cell = trim($cell);

        if ($cell === '') {
            return ['ids' => [], 'unmatched' => []];
        }

        $ids = [];
        $unmatched = [];

        foreach (preg_split('/[|;\n]+/', $cell) ?: [] as $piece) {
            $piece = trim($piece);

            if ($piece === '') {
                continue;
            }

            $found = $this->one($piece);

            if ($found !== null) {
                $ids[] = $found;

                continue;
            }

            // "x, facebook": try the pieces between commas, all or nothing.
            $parts = array_values(array_filter(array_map('trim', explode(',', $piece)), fn (string $part) => $part !== ''));
            $each = array_map($this->one(...), $parts);

            if (count($parts) > 1 && ! in_array(null, $each, true)) {
                $ids = [...$ids, ...array_values(array_filter($each, 'is_string'))];
            } else {
                $unmatched[] = $piece;
            }
        }

        return ['ids' => array_values(array_unique($ids)), 'unmatched' => array_values(array_unique($unmatched))];
    }

    /**
     * The one channel a name stands for, or null when none or several do.
     */
    private function one(string $name): ?string
    {
        $found = array_values(array_unique($this->index[self::key($name)] ?? []));

        return count($found) === 1 ? $found[0] : null;
    }

    private static function key(string $value): string
    {
        $value = mb_strtolower(trim($value));

        // "@ada" and "ada" are the same handle; "x: @ada" and "x:ada" too.
        return (string) preg_replace('/(^|:)\s*@/', '$1', $value);
    }
}
