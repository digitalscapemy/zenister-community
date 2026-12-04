<?php

namespace App\Api;

use App\Api\Problems\Problem;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

/**
 * Reading what a client sent, the strict way of docs/API.md section 1.1:
 * a field the API does not know is refused (`unknown_field`), never
 * swallowed, so a typo cannot pass in silence.
 */
final class Input
{
    /** Marks a part of a shape that may hold anything (`options`, `metadata`). */
    public const ANY = '*any*';

    /**
     * The query string, checked against `$rules`. Only the keys of `$rules`
     * may be sent.
     *
     * @param  array<string, mixed>  $rules
     * @return array<string, mixed>
     *
     * @throws Problem|ValidationException
     */
    public static function query(Request $request, array $rules): array
    {
        /** @var array<string, mixed> $query */
        $query = $request->query();

        self::strict($query, array_fill_keys(array_keys($rules), true));

        return Validator::make($query, $rules)->validate();
    }

    /**
     * The JSON body, with unknown fields refused. `$shape` lists the fields
     * that exist: `true` for a value, an array for an object, `['*' => …]`
     * for a list, Input::ANY for an object whose keys are free.
     *
     * @param  array<string, mixed>  $shape
     * @return array<string, mixed>
     *
     * @throws Problem
     */
    public static function body(Request $request, array $shape): array
    {
        /** @var array<string, mixed> $body */
        $body = $request->json()->all();

        self::strict($body, $shape);

        return $body;
    }

    /**
     * @param  array<array-key, mixed>  $input
     * @param  array<string, mixed>  $shape
     *
     * @throws Problem
     */
    public static function strict(array $input, array $shape): void
    {
        $unknown = self::unknown($input, $shape, '');

        if ($unknown !== []) {
            throw Problem::validation(array_map(
                fn (string $field) => Problem::field($field, 'unknown_field', 'This field is not known.'),
                $unknown,
            ));
        }
    }

    /**
     * `limit`: 1 to 100, 25 when absent. Outside the range is refused by
     * the rules, never cut down in silence.
     *
     * @return array<int, string>
     */
    public static function limitRule(): array
    {
        return ['sometimes', 'integer', 'min:1', 'max:100'];
    }

    /**
     * @return array<int, string>
     */
    public static function cursorRule(): array
    {
        return ['sometimes', 'string', 'max:1000'];
    }

    /**
     * "a,b" as ['a', 'b'] (docs/API.md section 1.7: several values = OR).
     *
     * @return list<string>
     */
    public static function csv(mixed $value): array
    {
        return is_string($value)
            ? array_values(array_filter(array_map('trim', explode(',', $value)), fn (string $item) => $item !== ''))
            : [];
    }

    /**
     * Several values of a filter, each one of `$allowed`.
     *
     * @param  list<string>  $allowed
     * @return list<string>
     *
     * @throws Problem
     */
    public static function oneOf(string $field, mixed $value, array $allowed): array
    {
        $values = self::csv($value);

        foreach ($values as $item) {
            if (! in_array($item, $allowed, true)) {
                throw Problem::invalid($field, 'invalid_value', 'Allowed values: '.implode(', ', $allowed).'.');
            }
        }

        return $values;
    }

    /**
     * A time with a `Z` or an offset. Without one it is refused: the API
     * never guesses a timezone.
     *
     * @throws Problem
     */
    public static function timestamp(string $field, mixed $value): CarbonImmutable
    {
        return ApiTime::parse($value)
            ?? throw Problem::invalid($field, 'invalid_timestamp', 'Send the time as ISO-8601 with a Z or an offset, for example 2026-12-01T09:00:00+08:00.');
    }

    /**
     * @param  array<array-key, mixed>  $input
     * @param  array<string, mixed>  $shape
     * @return list<string>
     */
    private static function unknown(array $input, array $shape, string $path): array
    {
        $unknown = [];

        foreach ($input as $key => $value) {
            $field = $path === '' ? (string) $key : "{$path}.{$key}";

            if (! array_key_exists($key, $shape)) {
                $unknown[] = $field;

                continue;
            }

            $inner = $shape[$key];

            if (! is_array($inner) || ! is_array($value)) {
                continue;
            }

            if (array_key_exists('*', $inner)) {
                foreach (array_values($value) as $index => $item) {
                    if (is_array($item) && is_array($inner['*'])) {
                        array_push($unknown, ...self::unknown($item, $inner['*'], "{$path}".($path === '' ? '' : '.')."{$key}[{$index}]"));
                    }
                }

                continue;
            }

            array_push($unknown, ...self::unknown($value, $inner, $field));
        }

        return $unknown;
    }
}
