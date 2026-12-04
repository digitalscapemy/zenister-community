<?php

namespace App\Api\OpenApi;

use LogicException;
use stdClass;
use Symfony\Component\Yaml\Yaml;

/**
 * Reads and writes the YAML of the OpenAPI document and its fragments in
 * one fixed style, so a regenerated file differs from the one before only
 * where the API changed:
 *
 *   - two spaces per level, a list's items one level under its key;
 *   - every string in double quotes, escaped as in JSON;
 *   - a key in quotes unless it is a plain word (`"200"`, `"$ref"`,
 *     `"/posts"`, `"application/json"`);
 *   - an empty list as `[]`, an empty object as `{}`.
 *
 * In memory a mapping is a PHP array and a sequence a list. An empty
 * mapping is an empty stdClass, so it can be told from an empty list.
 */
final class YamlWriter
{
    private const PLAIN_KEY = '/^[A-Za-z_][A-Za-z0-9_-]*$/';

    /** Words YAML would read as something other than a string. */
    private const RESERVED = ['true', 'false', 'null', 'yes', 'no', 'on', 'off', 'y', 'n'];

    /**
     * @return array<array-key, mixed>
     */
    public static function read(string $file): array
    {
        $data = self::normalise(Yaml::parseFile($file, Yaml::PARSE_OBJECT_FOR_MAP));

        if (! is_array($data)) {
            throw new LogicException("{$file} does not hold a mapping.");
        }

        return $data;
    }

    /**
     * @param  array<array-key, mixed>  $data
     */
    public static function dump(array $data): string
    {
        return implode("\n", self::mapping($data, 0))."\n";
    }

    /**
     * Mappings as arrays all the way down; an empty mapping stays an object.
     */
    private static function normalise(mixed $value): mixed
    {
        if ($value instanceof stdClass) {
            $items = get_object_vars($value);

            return $items === [] ? $value : array_map(self::normalise(...), $items);
        }

        return is_array($value) ? array_map(self::normalise(...), $value) : $value;
    }

    /**
     * @param  array<array-key, mixed>  $map
     * @return list<string>
     */
    private static function mapping(array $map, int $indent): array
    {
        $pad = str_repeat(' ', $indent);
        $lines = [];

        foreach ($map as $key => $value) {
            $name = self::key((string) $key);

            if (! is_array($value) || $value === []) {
                $lines[] = "{$pad}{$name}: ".self::scalar($value);

                continue;
            }

            $lines[] = "{$pad}{$name}:";

            array_push($lines, ...(array_is_list($value) ? self::sequence($value, $indent + 2) : self::mapping($value, $indent + 2)));
        }

        return $lines;
    }

    /**
     * @param  list<mixed>  $items
     * @return list<string>
     */
    private static function sequence(array $items, int $indent): array
    {
        $pad = str_repeat(' ', $indent);
        $lines = [];

        foreach ($items as $item) {
            if (! is_array($item) || $item === []) {
                $lines[] = "{$pad}- ".self::scalar($item);

                continue;
            }

            if (array_is_list($item)) {
                throw new LogicException('A list inside a list is not written by this writer.');
            }

            // The first key sits on the line of the dash, the rest under it.
            $inner = self::mapping($item, $indent + 2);
            $inner[0] = "{$pad}- ".substr($inner[0], $indent + 2);

            array_push($lines, ...$inner);
        }

        return $lines;
    }

    private static function key(string $key): string
    {
        return preg_match(self::PLAIN_KEY, $key) === 1 && ! in_array(strtolower($key), self::RESERVED, true)
            ? $key
            : self::quote($key);
    }

    private static function scalar(mixed $value): string
    {
        return match (true) {
            $value === null => 'null',
            $value === [] => '[]',
            $value instanceof stdClass => '{}',
            is_bool($value) => $value ? 'true' : 'false',
            is_int($value) => (string) $value,
            is_float($value) => rtrim(rtrim(sprintf('%.10F', $value), '0'), '.'),
            is_string($value) => self::quote($value),
            default => throw new LogicException('Only scalars, lists and mappings can be written.'),
        };
    }

    private static function quote(string $value): string
    {
        return (string) json_encode($value, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
    }
}
