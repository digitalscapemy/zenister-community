<?php

namespace App\Api\Pagination;

use App\Api\Problems\Problem;
use Closure;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Symfony\Component\HttpFoundation\Response;

/**
 * The one pagination style of the API (docs/API.md section 1.6): `limit`
 * and an opaque `cursor`; the answer is `{ data, next_cursor }`.
 *
 * A page is found by position (the sort value and the ID of the last row),
 * never by offset, so rows added or removed in between neither repeat nor
 * skip. The ID breaks ties; rows without a sort value come last.
 *
 * A cursor is signed, valid for 24 hours, and tied to the filters and the
 * sort it was made with. Anything else is `400 invalid_cursor`.
 */
final class CursorPaginator
{
    /**
     * @template TModel of Model
     *
     * @param  Builder<TModel>  $query  Already filtered, not yet ordered.
     * @param  literal-string  $column  The sort column, qualified when the query joins. Never from user input.
     * @param  literal-string  $idColumn  The tie breaker, unique per row.
     * @param  Closure(TModel): (string|int|null)  $value  The row's raw sort value, as stored.
     * @param  Closure(TModel): (string|int)  $id  The row's tie breaker.
     * @param  string  $fingerprint  Everything that shapes the list: filters, sort, workspace.
     * @return array{0: Collection<int, TModel>, 1: string|null} The rows and `next_cursor`.
     */
    public static function paginate(
        Builder $query,
        string $column,
        string $idColumn,
        bool $descending,
        int $limit,
        ?string $cursor,
        string $fingerprint,
        Closure $value,
        Closure $id,
    ): array {
        $direction = $descending ? 'desc' : 'asc';
        $operator = $descending ? '<' : '>';

        if ($cursor !== null) {
            [$afterValue, $afterId] = self::decode($cursor, $fingerprint);

            $query->where(function (Builder $query) use ($column, $idColumn, $operator, $afterValue, $afterId) {
                if ($afterValue === null) {
                    // Already among the rows without a value: only the ID moves on.
                    $query->whereNull($column)->where($idColumn, $operator, $afterId);

                    return;
                }

                $query->where($column, $operator, $afterValue)
                    ->orWhere(fn (Builder $tie) => $tie->where($column, $afterValue)->where($idColumn, $operator, $afterId))
                    ->orWhereNull($column);
            });
        }

        $rows = $query
            ->orderByRaw("case when {$column} is null then 1 else 0 end")
            ->orderBy($column, $direction)
            ->orderBy($idColumn, $direction)
            ->limit($limit + 1)
            ->get();

        if ($rows->count() <= $limit) {
            return [$rows, null];
        }

        $rows = $rows->take($limit)->values();
        /** @var TModel $last */
        $last = $rows->last();

        return [$rows, self::encode($value($last), $id($last), $fingerprint)];
    }

    /**
     * A position another part of the app keeps (an offset, or the cursor of
     * an action that pages by itself) as a `next_cursor`: signed, valid for
     * 24 hours and tied to the same filters, like every other cursor.
     */
    public static function seal(string|int $position, string $fingerprint): string
    {
        return self::encode($position, 0, $fingerprint);
    }

    /**
     * The position behind a cursor made by `seal()`.
     *
     * @throws Problem invalid_cursor
     */
    public static function open(string $cursor, string $fingerprint): string|int
    {
        return self::decode($cursor, $fingerprint)[0] ?? throw new Problem('invalid_cursor', Response::HTTP_BAD_REQUEST, 'This cursor is damaged. Start again without a cursor.');
    }

    /**
     * One page of rows that are already in memory and in order.
     *
     * @template TRow
     *
     * @param  list<TRow>  $rows
     * @return array{0: list<TRow>, 1: string|null} The page and `next_cursor`.
     */
    public static function slice(array $rows, int $limit, ?string $cursor, string $fingerprint): array
    {
        $offset = $cursor === null ? 0 : max(0, (int) self::open($cursor, $fingerprint));
        $page = array_slice($rows, $offset, $limit);

        return [$page, $offset + $limit < count($rows) ? self::seal($offset + $limit, $fingerprint) : null];
    }

    private static function encode(string|int|null $value, string|int $id, string $fingerprint): string
    {
        $payload = self::base64(json_encode([
            'v' => $value,
            'i' => $id,
            'f' => substr(hash('sha256', $fingerprint), 0, 16),
            't' => now()->getTimestamp(),
        ], JSON_THROW_ON_ERROR));

        return $payload.'.'.self::signature($payload);
    }

    /**
     * @return array{0: string|int|null, 1: string|int}
     */
    private static function decode(string $cursor, string $fingerprint): array
    {
        [$payload, $signature] = [...explode('.', $cursor, 2), ''];

        $data = hash_equals(self::signature($payload), $signature)
            ? json_decode((string) base64_decode(strtr($payload, '-_', '+/'), true), true)
            : null;

        $valid = is_array($data)
            && array_key_exists('v', $data)
            && (is_string($data['i'] ?? null) || is_int($data['i'] ?? null))
            && ($data['v'] === null || is_string($data['v']) || is_int($data['v']))
            && ($data['f'] ?? null) === substr(hash('sha256', $fingerprint), 0, 16)
            && is_int($data['t'] ?? null)
            && $data['t'] > now()->subHours((int) config('api.cursor_ttl_hours'))->getTimestamp();

        if (! $valid) {
            throw new Problem('invalid_cursor', Response::HTTP_BAD_REQUEST, 'This cursor is damaged, has expired, or was made with other filters or another sort. Start again without a cursor.');
        }

        return [$data['v'], $data['i']];
    }

    private static function signature(string $payload): string
    {
        return substr(self::base64(hash_hmac('sha256', $payload, (string) config('app.key'), true)), 0, 22);
    }

    private static function base64(string $bytes): string
    {
        return rtrim(strtr(base64_encode($bytes), '+/', '-_'), '=');
    }
}
