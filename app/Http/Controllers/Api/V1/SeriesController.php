<?php

namespace App\Http\Controllers\Api\V1;

use App\Actions\Series\StopSeries;
use App\Actions\Series\UpdateSeries;
use App\Api\ApiContext;
use App\Api\ApiTime;
use App\Api\Input;
use App\Api\Pagination\CursorPaginator;
use App\Api\Problems\Problem;
use App\Api\PublicId;
use App\Models\PostSeries;
use App\Posts\SeriesInput;
use App\Posts\SeriesPresenter;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;

/**
 * Repeating posts (docs/API.md section 4.9). A series starts with `repeat`
 * on `POST /posts`; here it is read, changed "from now on", paused, and
 * ended. Every occurrence is an ordinary post with `series_id`.
 *
 * A series only ever writes real posts, so a test key reads series and
 * never changes them.
 */
class SeriesController extends ApiController
{
    private const STATUSES = [PostSeries::ACTIVE, PostSeries::PAUSED, PostSeries::ENDED];

    /**
     * E34 · `GET /series`. Sort: `-created_at` (fixed).
     */
    public function index(Request $request): JsonResponse
    {
        $query = Input::query($request, [
            'status' => ['sometimes', 'string'],
            'limit' => Input::limitRule(),
            'cursor' => Input::cursorRule(),
        ]);

        $context = $this->context($request);
        $statuses = Input::oneOf('status', $query['status'] ?? null, self::STATUSES);

        $series = PostSeries::query()
            ->where('team_id', $context->team->id)
            ->when($statuses !== [], fn ($series) => $series->whereIn('status', $statuses));

        [$rows, $next] = CursorPaginator::paginate(
            $series,
            'created_at',
            'id',
            true,
            (int) ($query['limit'] ?? 25),
            $query['cursor'] ?? null,
            "series|{$context->team->id}|".implode(',', $statuses),
            fn (PostSeries $series) => $series->getRawOriginal('created_at'),
            fn (PostSeries $series) => $series->id,
        );

        return $this->page(array_values($rows->map(fn (PostSeries $series) => self::present($series, $context))->all()), $next);
    }

    /**
     * `GET /series/{series_id}`.
     */
    public function show(Request $request): JsonResponse
    {
        Input::query($request, []);

        $context = $this->context($request);

        return response()->json(self::present($this->find($request, $context), $context));
    }

    /**
     * E35 · `PATCH /series/{series_id}`: the rule, the time of day, the
     * content (`from_post_id`: take it from this occurrence) or the status.
     * Only occurrences that have not gone out and that nobody changed by
     * hand follow. `status: "ended"` is final and removes them.
     */
    public function update(Request $request, UpdateSeries $update, StopSeries $stop): JsonResponse
    {
        $body = Input::body($request, [
            'status' => true,
            'frequency' => true,
            'interval' => true,
            'weekdays' => true,
            'ends' => ['type' => true, 'count' => true, 'at' => true],
            'time' => true,
            'from_post_id' => true,
        ]);

        $input = Validator::make($body, [
            ...SeriesInput::rules('', false),
            'time' => ['sometimes', 'string', 'regex:/^([01]\d|2[0-3]):[0-5]\d$/'],
            'from_post_id' => ['sometimes', 'string'],
            'status' => ['sometimes', Rule::in(self::STATUSES)],
        ])->validate();

        $context = $this->context($request);
        $context->requireLive('change a repeating post: its posts are real');

        $series = $this->find($request, $context);

        if ($series->status === PostSeries::ENDED) {
            throw Problem::invalidState('This series has ended and cannot be changed.', PostSeries::ENDED, [PostSeries::ACTIVE, PostSeries::PAUSED]);
        }

        if (isset($input['from_post_id'])) {
            $input['from_post_id'] = PublicId::uuid(PublicId::POST, $input['from_post_id'])
                ?? throw Problem::invalid('from_post_id', 'unknown_reference', 'That post is not part of this series.');
        }

        if (($input['status'] ?? null) === PostSeries::ENDED) {
            if (count($input) > 1) {
                throw Problem::invalid('status', 'mutually_exclusive', 'Ending a series cannot be combined with other changes.');
            }

            return response()->json(self::present($stop->handle($context->actor, $series), $context));
        }

        return response()->json(self::present($update->handle($context->actor, $series, $input), $context));
    }

    /**
     * The Series object: the app's own shape (App\Posts\SeriesPresenter)
     * with a public ID and times in UTC.
     *
     * @return array<string, mixed>
     */
    public static function present(PostSeries $series, ApiContext $context): array
    {
        $row = SeriesPresenter::one($series, $context->posts());

        unset($row['can']);

        return [
            ...$row,
            'id' => PublicId::encode(PublicId::SERIES, $series->id),
            'next_run_at' => ApiTime::fromIso($row['next_run_at']),
            'created_at' => ApiTime::format($series->created_at),
            'updated_at' => ApiTime::format($series->updated_at),
        ];
    }

    private function find(Request $request, ApiContext $context): PostSeries
    {
        $id = $this->id($request, 'series', PublicId::SERIES, 'series');

        $series = PostSeries::query()->where('team_id', $context->team->id)->find($id)
            ?? throw Problem::notFound('series', $request->route('series'));

        return $series->setRelation('team', $context->team);
    }
}
