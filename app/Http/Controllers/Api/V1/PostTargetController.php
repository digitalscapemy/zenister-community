<?php

namespace App\Http\Controllers\Api\V1;

use App\Actions\Posts\ReschedulePost;
use App\Actions\Posts\SavePost;
use App\Api\ApiContext;
use App\Api\Input;
use App\Api\Pagination\CursorPaginator;
use App\Api\Problems\Problem;
use App\Api\PublicId;
use App\Api\Resources\PostResource;
use App\Connectors\ConnectorCatalog;
use App\Enums\PostTargetStatus;
use App\Enums\PublishErrorClass;
use App\Models\Post;
use App\Models\PostMedia;
use App\Models\PostTarget;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;

/**
 * Post targets (docs/API.md section 4.6): one post for one channel. The
 * flat list feeds calendars and "by channel" views; a single target can be
 * changed without touching the others.
 */
class PostTargetController extends ApiController
{
    private const SORTS = [
        'scheduled_at' => ['scheduled_at', false],
        '-scheduled_at' => ['scheduled_at', true],
        '-published_at' => ['published_at', true],
    ];

    /** A status as the API names it => the engine's statuses behind it. */
    private const STATUSES = [
        'draft' => ['draft'],
        'scheduled' => ['scheduled', 'queued'],
        'publishing' => ['publishing', 'processing'],
        'retrying' => ['retrying'],
        'published' => ['published'],
        'failed' => ['failed'],
    ];

    public function __construct(private PostResource $resource) {}

    /**
     * E26 · `GET /post_targets`. Sort: `scheduled_at` (default),
     * `-scheduled_at`, `-published_at`. `from` and `to` filter on
     * `scheduled_at`, as the half-open range `[from, to)`.
     */
    public function index(Request $request, ConnectorCatalog $catalog): JsonResponse
    {
        $query = Input::query($request, [
            'channel_id' => ['sometimes', 'string'],
            'platform' => ['sometimes', 'string'],
            'status' => ['sometimes', 'string'],
            'error_class' => ['sometimes', 'string'],
            'post_id' => ['sometimes', 'string'],
            'from' => ['sometimes', 'string'],
            'to' => ['sometimes', 'string'],
            'updated_since' => ['sometimes', 'string'],
            'sort' => ['sometimes', 'string', 'in:'.implode(',', array_keys(self::SORTS))],
            'limit' => Input::limitRule(),
            'cursor' => Input::cursorRule(),
        ]);

        $context = $this->context($request);

        $statuses = array_merge(...array_values(array_intersect_key(self::STATUSES, array_flip(Input::oneOf('status', $query['status'] ?? null, array_keys(self::STATUSES))))));
        $platforms = Input::oneOf('platform', $query['platform'] ?? null, $catalog->platforms());
        $classes = Input::oneOf('error_class', $query['error_class'] ?? null, array_column(PublishErrorClass::cases(), 'value'));
        // An ID of the wrong kind matches nothing.
        $channels = array_map(fn (string $id) => PublicId::uuid(PublicId::CHANNEL, $id) ?? '', Input::csv($query['channel_id'] ?? null));
        $posts = array_map(fn (string $id) => PublicId::uuid(PublicId::POST, $id) ?? '', Input::csv($query['post_id'] ?? null));
        $from = isset($query['from']) ? Input::timestamp('from', $query['from']) : null;
        $to = isset($query['to']) ? Input::timestamp('to', $query['to']) : null;
        $since = isset($query['updated_since']) ? Input::timestamp('updated_since', $query['updated_since']) : null;
        $sort = $query['sort'] ?? 'scheduled_at';

        $targets = $this->targets($context)
            ->when($statuses !== [], fn (Builder $targets) => $targets->whereIn('status', $statuses))
            ->when($platforms !== [], fn (Builder $targets) => $targets->whereIn('platform', $platforms))
            ->when($classes !== [], fn (Builder $targets) => $targets->whereIn('error_class', $classes))
            ->when($channels !== [], fn (Builder $targets) => $targets->whereIn('channel_id', $channels))
            ->when($posts !== [], fn (Builder $targets) => $targets->whereIn('post_id', $posts))
            ->when($from !== null, fn (Builder $targets) => $targets->where('scheduled_at', '>=', $from))
            ->when($to !== null, fn (Builder $targets) => $targets->where('scheduled_at', '<', $to))
            ->when($since !== null, fn (Builder $targets) => $targets->where('updated_at', '>=', $since));

        [$column, $descending] = self::SORTS[$sort];

        [$rows, $next] = CursorPaginator::paginate(
            $targets,
            $column,
            'id',
            $descending,
            (int) ($query['limit'] ?? 25),
            $query['cursor'] ?? null,
            'post_targets|'.$context->team->id.'|'.($context->livemode() ? 'live' : 'test').'|'.json_encode([$sort, $statuses, $platforms, $classes, $channels, $posts, $query['from'] ?? null, $query['to'] ?? null, $query['updated_since'] ?? null]),
            fn (PostTarget $target) => $target->getRawOriginal($column),
            fn (PostTarget $target) => $target->id,
        );

        return $this->page($this->resource->targets($rows, $context), $next);
    }

    /**
     * E27 · `PATCH /post_targets/{post_target_id}`: change one target's
     * own text, media, time or options (a drag in a calendar). `options`
     * replaces the whole object.
     */
    public function update(Request $request, SavePost $save, ReschedulePost $reschedule): JsonResponse
    {
        $body = Input::body($request, [
            'text' => true,
            'media' => ['*' => ['media_id' => true, 'alt_text' => true]],
            'scheduled_at' => true,
            'options' => Input::ANY,
        ]);

        Validator::make($body, [
            'text' => ['sometimes', 'nullable', 'string', 'max:100000'],
            'media' => ['sometimes', 'nullable', 'array', 'max:20'],
            'media.*' => ['array'],
            'media.*.media_id' => ['required', 'string'],
            'media.*.alt_text' => ['nullable', 'string', 'max:2000'],
            'scheduled_at' => ['sometimes', 'string'],
            'options' => ['sometimes', 'nullable', 'array'],
        ])->validate();

        if ($body === []) {
            throw Problem::invalid('text', 'required', 'Send at least one of text, media, scheduled_at or options.');
        }

        $context = $this->context($request);
        $id = $this->id($request, 'target', PublicId::POST_TARGET, 'post_target');

        $target = $this->targets($context)->find($id) ?? throw Problem::notFound('post_target', $request->route('target'));

        if (! in_array($target->status, [PostTargetStatus::Draft, PostTargetStatus::Scheduled, PostTargetStatus::Failed], true)) {
            throw Problem::invalidState('A target that is being published or has gone out cannot be changed.', $target->status->publicValue(), ['draft', 'scheduled', 'failed']);
        }

        $time = null;

        if (array_key_exists('scheduled_at', $body)) {
            $time = Input::timestamp('scheduled_at', $body['scheduled_at']);

            if ($time->isBefore(now()->subMinute())) {
                throw Problem::invalid('scheduled_at', 'in_the_past', 'Must be in the future.');
            }
        }

        /** @var Post $post */
        $post = Post::query()->where('team_id', $context->team->id)->findOrFail($target->post_id);

        DB::transaction(function () use ($context, $post, $target, $body, $time, $save, $reschedule) {
            $moves = $time !== null && $target->status === PostTargetStatus::Scheduled;
            $content = array_intersect_key($body, array_flip(['text', 'media', 'options']));

            // A draft's own time is part of its content; a scheduled target is moved.
            if ($content !== [] || ($time !== null && ! $moves)) {
                $save->handle($context->actor, $context->team, [
                    'targets' => $this->rows($post, $target, $content, $moves ? null : $time?->toIso8601String()),
                ], $post);
            }

            // A failed target only becomes a draft through that save: its own time is set once it is one.
            if ($time !== null && $target->status === PostTargetStatus::Failed) {
                $save->handle($context->actor, $context->team, [
                    'targets' => $this->rows($post, $target, [], $time->toIso8601String()),
                ], $post->refresh());
            }

            if ($moves) {
                $reschedule->handle($context->actor, $post->refresh(), $time->toIso8601String(), null, $target->id);
            }
        });

        return response()->json($this->resource->targets([$target->refresh()], $context)[0]);
    }

    /**
     * Every target of the post as SavePost takes them, unchanged but for
     * the one being edited. SavePost replaces the whole list, so the others
     * are sent back exactly as they are.
     *
     * @param  array<string, mixed>  $content
     * @return list<array<string, mixed>>
     */
    private function rows(Post $post, PostTarget $edited, array $content, ?string $time): array
    {
        $media = PostMedia::query()->where('post_id', $post->id)->whereNotNull('post_target_id')->where('part', 0)->orderBy('position')->get()->groupBy('post_target_id');

        $rows = [];

        foreach ($post->targets()->get() as $target) {
            if ($target->status->isPublished()) {
                continue;
            }

            $row = [
                'channel_id' => $target->channel_id,
                'text' => $target->body_override,
                'options' => $target->options,
                'post_type' => $target->post_type,
                'media' => $target->has_media_override
                    ? collect($media->get($target->id, []))->map(fn (PostMedia $item) => ['media_id' => $item->media_id, 'alt_text' => $item->alt_text])->values()->all()
                    : null,
                'scheduled_at' => $target->status === PostTargetStatus::Draft && $target->has_time_override ? $target->scheduled_at?->toIso8601String() : null,
            ];

            if ($target->id === $edited->id) {
                if (array_key_exists('text', $content)) {
                    $row['text'] = $content['text'];
                }

                if (array_key_exists('options', $content)) {
                    $row['options'] = $content['options'];
                }

                if (array_key_exists('media', $content)) {
                    $row['media'] = $content['media'] === null ? null : array_map(fn (array $item) => [
                        'media_id' => PublicId::uuid(PublicId::MEDIA, $item['media_id'])
                            ?? throw Problem::invalid('media', 'unknown_reference', 'Media does not exist in this workspace.'),
                        'alt_text' => $item['alt_text'] ?? null,
                    ], array_values($content['media']));
                }

                if ($time !== null) {
                    $row['scheduled_at'] = $time;
                }
            }

            $rows[] = $row;
        }

        return $rows;
    }

    /**
     * Targets of the key's workspace and mode, of posts that still exist.
     *
     * @return Builder<PostTarget>
     */
    private function targets(ApiContext $context): Builder
    {
        return PostTarget::query()
            ->where('team_id', $context->team->id)
            ->whereHas('post', fn (Builder $post) => $post->where('livemode', $context->livemode())->whereNull('deleted_at'));
    }
}
