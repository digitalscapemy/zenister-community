<?php

namespace App\Http\Controllers\Api\V1;

use App\Actions\Posts\DeletePost;
use App\Actions\Posts\DuplicatePost;
use App\Actions\Posts\PublishPostNow;
use App\Actions\Posts\RetryTarget;
use App\Api\ApiContext;
use App\Api\ApiTime;
use App\Api\Input;
use App\Api\Pagination\CursorPaginator;
use App\Api\Posts\PostInput;
use App\Api\Posts\PostWriter;
use App\Api\Posts\Preflight;
use App\Api\Problems\Problem;
use App\Api\PublicId;
use App\Api\Resources\PostResource;
use App\Connectors\ConnectorCatalog;
use App\Enums\PostStatus;
use App\Enums\PostTargetStatus;
use App\Models\Post;
use App\Models\PostTarget;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;
use Symfony\Component\HttpFoundation\Response;

/**
 * Posts (docs/API.md section 4.5). Every write runs the action the
 * composer runs (App\Actions\Posts), as the member who created the key, so
 * validation, plan limits and permissions are the same on every surface.
 *
 * A key only ever sees posts of its own mode: a test key the posts made in
 * test mode, a live key the real ones.
 */
class PostController extends ApiController
{
    private const SORTS = [
        '-created_at' => ['created_at', true],
        'created_at' => ['created_at', false],
        'scheduled_at' => ['scheduled_at', false],
        '-scheduled_at' => ['scheduled_at', true],
    ];

    /** `source` as the API names it => `posts.origin`. */
    private const SOURCES = ['app' => 'web', 'api' => 'api', 'mcp' => 'mcp', 'batch' => 'batch', 'flow' => 'flow', 'series' => 'series'];

    public function __construct(
        private PostResource $resource,
        private PostWriter $writer,
    ) {}

    /**
     * E19 · `GET /posts`. Sort: `-created_at` (default), `created_at`,
     * `scheduled_at`, `-scheduled_at`. `from` and `to` filter on
     * `scheduled_at`, as the half-open range `[from, to)`.
     */
    public function index(Request $request, ConnectorCatalog $catalog): JsonResponse
    {
        $query = Input::query($request, [
            'status' => ['sometimes', 'string'],
            'channel_id' => ['sometimes', 'string'],
            'platform' => ['sometimes', 'string'],
            'source' => ['sometimes', 'string'],
            'series_id' => ['sometimes', 'string'],
            'batch_id' => ['sometimes', 'string'],
            'q' => ['sometimes', 'string', 'max:200'],
            'from' => ['sometimes', 'string'],
            'to' => ['sometimes', 'string'],
            'updated_since' => ['sometimes', 'string'],
            'sort' => ['sometimes', 'string', 'in:'.implode(',', array_keys(self::SORTS))],
            'limit' => Input::limitRule(),
            'cursor' => Input::cursorRule(),
        ]);

        $context = $this->context($request);

        $statuses = Input::oneOf('status', $query['status'] ?? null, array_column(PostStatus::cases(), 'value'));
        $platforms = Input::oneOf('platform', $query['platform'] ?? null, $catalog->platforms());
        $sources = array_map(fn (string $source) => self::SOURCES[$source], Input::oneOf('source', $query['source'] ?? null, array_keys(self::SOURCES)));
        // An ID that is not a channel's matches nothing.
        $channels = array_map(fn (string $id) => PublicId::uuid(PublicId::CHANNEL, $id) ?? '', Input::csv($query['channel_id'] ?? null));
        $from = isset($query['from']) ? Input::timestamp('from', $query['from']) : null;
        $to = isset($query['to']) ? Input::timestamp('to', $query['to']) : null;
        $since = isset($query['updated_since']) ? Input::timestamp('updated_since', $query['updated_since']) : null;
        $search = trim((string) ($query['q'] ?? ''));
        $sort = $query['sort'] ?? '-created_at';

        $posts = $this->posts($context)
            ->when($statuses !== [], fn (Builder $posts) => $posts->whereIn('status', $statuses))
            ->when($sources !== [], fn (Builder $posts) => $posts->whereIn('origin', $sources))
            // An ID that is not a series' or a batch's matches nothing.
            ->when(isset($query['series_id']), fn (Builder $posts) => $posts->where('series_id', PublicId::uuid(PublicId::SERIES, $query['series_id']) ?? ''))
            ->when(isset($query['batch_id']), fn (Builder $posts) => $posts->where('batch_import_id', PublicId::uuid(PublicId::BATCH, $query['batch_id']) ?? ''))
            ->when($channels !== [], fn (Builder $posts) => $posts->whereHas('targets', fn (Builder $targets) => $targets->whereIn('channel_id', $channels)))
            ->when($platforms !== [], fn (Builder $posts) => $posts->whereHas('targets', fn (Builder $targets) => $targets->whereIn('platform', $platforms)))
            ->when($from !== null, fn (Builder $posts) => $posts->where('scheduled_at', '>=', $from))
            ->when($to !== null, fn (Builder $posts) => $posts->where('scheduled_at', '<', $to))
            ->when($since !== null, fn (Builder $posts) => $posts->where(fn (Builder $posts) => $posts
                ->where('updated_at', '>=', $since)
                ->orWhereHas('targets', fn (Builder $targets) => $targets->where('updated_at', '>=', $since))))
            ->when($search !== '', function (Builder $posts) use ($search) {
                $like = '%'.addcslashes(mb_strtolower($search), '%_\\').'%';

                $posts->where(fn (Builder $posts) => $posts
                    ->whereRaw("lower(body) like ? escape '\\'", [$like])
                    ->orWhereHas('targets', fn (Builder $targets) => $targets->whereRaw("lower(body_override) like ? escape '\\'", [$like])));
            });

        [$column, $descending] = self::SORTS[$sort];

        [$rows, $next] = CursorPaginator::paginate(
            $posts,
            $column,
            'id',
            $descending,
            (int) ($query['limit'] ?? 25),
            $query['cursor'] ?? null,
            'posts|'.$context->team->id.'|'.($context->livemode() ? 'live' : 'test').'|'.json_encode([$sort, $statuses, $sources, $channels, $platforms, $query['from'] ?? null, $query['to'] ?? null, $query['updated_since'] ?? null, $search, $query['series_id'] ?? null, $query['batch_id'] ?? null]),
            fn (Post $post) => $post->getRawOriginal($column),
            fn (Post $post) => $post->id,
        );

        return $this->page($this->resource->many($rows, $context), $next);
    }

    /**
     * E17 · `POST /posts`: a draft, now, at a time, or the next free slot
     * of each channel's queue. With `repeat` the post becomes the first of
     * a series (section 4.9).
     */
    public function store(Request $request): JsonResponse
    {
        $context = $this->context($request);

        $post = $this->writer->create($context, PostInput::from($request, $context));

        return $this->post($post, $context, Response::HTTP_CREATED);
    }

    /**
     * E18 · `POST /posts/validate`: the preflight, without creating
     * anything. Always 200 when the body is well formed.
     */
    public function preflight(Request $request): JsonResponse
    {
        $context = $this->context($request);
        $input = PostInput::from($request, $context);

        $result = $this->writer->dryRun($context, $input);

        $issues = Preflight::issues($result['report'], $input->channelOrder);

        // Mode "queue" for a channel without a free slot: said here, as the create would refuse it.
        foreach ($result['no_queue_slots'] as $channelId) {
            $index = array_search($channelId, $input->channelOrder, true);

            $issues[] = [
                'target_index' => $index === false ? null : $index,
                'channel_id' => PublicId::encode(PublicId::CHANNEL, $channelId),
                'severity' => 'error',
                'code' => 'no_queue_slots',
                'field' => 'schedule.mode',
                'message' => 'This channel has no free queue slot.',
                'limit' => null,
                'actual' => null,
            ];
        }

        return response()->json([
            'valid' => $result['report']->valid() && $result['no_queue_slots'] === [],
            'issues' => $issues,
            'resolved' => [
                'targets' => array_map(fn (array $target) => [
                    'channel_id' => PublicId::encode(PublicId::CHANNEL, $target['channel_id']),
                    'scheduled_at' => ApiTime::fromIso($target['scheduled_at']),
                ], $result['targets']),
            ],
        ]);
    }

    /**
     * E20 · `GET /posts/{post_id}`.
     */
    public function show(Request $request): JsonResponse
    {
        Input::query($request, []);

        $context = $this->context($request);

        return $this->post($this->find($request, $context), $context);
    }

    /**
     * E21 · `PATCH /posts/{post_id}`. Fields that are not sent stay.
     * `targets` replaces the targets that have not gone out.
     */
    public function update(Request $request): JsonResponse
    {
        $context = $this->context($request);
        $post = $this->find($request, $context);

        return $this->post($this->writer->update($context, $post, PostInput::from($request, $context, $post)), $context);
    }

    /**
     * E22 · `DELETE /posts/{post_id}`. What is already on a platform stays there.
     */
    public function destroy(Request $request, DeletePost $action): Response
    {
        $context = $this->context($request);

        $action->handle($context->actor, $this->find($request, $context));

        return response()->noContent();
    }

    /**
     * E23 · `POST /posts/{post_id}/publish`: publish a draft or a
     * scheduled post now.
     */
    public function publish(Request $request, PublishPostNow $action): JsonResponse
    {
        Input::body($request, []);

        $context = $this->context($request);
        $post = $this->find($request, $context);

        if (! in_array($post->status, [PostStatus::Draft, PostStatus::Scheduled], true)) {
            throw Problem::invalidState('Only a draft or a scheduled post can be published now.', $post->status->value, ['draft', 'scheduled']);
        }

        return $this->post($action->handle($context->actor, $post), $context);
    }

    /**
     * E24 · `POST /posts/{post_id}/retry`: try the failed targets again.
     * Targets that went out are not touched.
     */
    public function retry(Request $request, RetryTarget $action): JsonResponse
    {
        $body = Input::body($request, ['target_ids' => true]);

        $input = Validator::make($body, [
            'target_ids' => ['sometimes', 'array', 'min:1', 'max:50'],
            'target_ids.*' => ['string', 'distinct'],
        ])->validate();

        $context = $this->context($request);
        $post = $this->find($request, $context);

        $targets = PostTarget::query()->where('team_id', $context->team->id)->where('post_id', $post->id)->get()->keyBy('id');
        $wanted = $targets->filter(fn (PostTarget $target) => $target->status === PostTargetStatus::Failed);

        if (isset($input['target_ids'])) {
            $wanted = collect();

            foreach (array_values($input['target_ids']) as $index => $publicId) {
                $target = $targets->get(PublicId::uuid(PublicId::POST_TARGET, $publicId) ?? '')
                    ?? throw Problem::invalid("target_ids[{$index}]", 'unknown_reference', 'This post has no such target.');

                if ($target->status !== PostTargetStatus::Failed) {
                    throw Problem::invalidState('Only a failed target can be tried again.', $target->status->publicValue(), ['failed']);
                }

                $wanted->push($target);
            }
        }

        if ($wanted->isEmpty()) {
            throw Problem::invalidState('This post has no failed targets to try again.', $post->status->value, ['partial', 'failed']);
        }

        foreach ($wanted as $target) {
            $post = $action->handle($context->actor, $post, $target);
        }

        return $this->post($post, $context);
    }

    /**
     * E25 · `POST /posts/{post_id}/duplicate`: a copy as a new draft.
     * Text, media, targets and options are copied; times are not.
     */
    public function duplicate(Request $request, DuplicatePost $action): JsonResponse
    {
        Input::body($request, []);

        $context = $this->context($request);

        $copy = $action->handle($context->actor, $this->find($request, $context));

        $copy->forceFill([
            'origin' => 'api',
            'livemode' => $context->livemode(),
            'api_key_id' => $context->key->id,
        ])->save();

        return $this->post($copy, $context, Response::HTTP_CREATED);
    }

    private function post(Post $post, ApiContext $context, int $status = Response::HTTP_OK): JsonResponse
    {
        $post->unsetRelations();

        return response()->json($this->resource->one($post, $context), $status);
    }

    /**
     * Posts of the key's workspace and mode.
     *
     * @return Builder<Post>
     */
    private function posts(ApiContext $context): Builder
    {
        return Post::query()->where('team_id', $context->team->id)->where('livemode', $context->livemode());
    }

    /**
     * The post in the path, looked up inside the key's workspace and mode.
     */
    private function find(Request $request, ApiContext $context): Post
    {
        $id = $this->id($request, 'post', PublicId::POST, 'post');

        return $this->posts($context)->find($id) ?? throw Problem::notFound('post', $request->route('post'));
    }
}
