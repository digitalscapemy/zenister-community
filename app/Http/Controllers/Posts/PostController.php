<?php

namespace App\Http\Controllers\Posts;

use App\Actions\Engine\StartAfterPublish;
use App\Actions\Flows\RetryRun;
use App\Actions\Posts\DeletePost;
use App\Actions\Posts\DuplicatePost;
use App\Actions\Posts\PublishPostNow;
use App\Actions\Posts\ReschedulePost;
use App\Actions\Posts\RetryTarget;
use App\Actions\Posts\SavePost;
use App\Actions\Posts\SchedulePost;
use App\Actions\Posts\UnschedulePost;
use App\Connectors\Contracts\Publisher;
use App\Connectors\Manifest\Manifest;
use App\Connectors\Manifest\PostType;
use App\Connectors\Runtime\ChannelContexts;
use App\Connectors\Runtime\ConnectorRegistry;
use App\Entitlements\Entitlements;
use App\Entitlements\Limit;
use App\Enums\ChannelStatus;
use App\Http\Controllers\Controller;
use App\Http\Requests\Posts\SavePostRequest;
use App\Http\Requests\Posts\SchedulePostRequest;
use App\Models\Channel;
use App\Models\FlowRun;
use App\Models\Post;
use App\Models\PostTarget;
use App\Models\Team;
use App\Posts\AfterPublishOutcomes;
use App\Posts\PostAccess;
use App\Posts\PostPresenter;
use App\Posts\PostQuery;
use App\Posts\PostValidator;
use App\Posts\ScheduleTime;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Symfony\Component\HttpFoundation\Response;

/**
 * Posts for the composer and the Plan screen, under `/{workspace}/posts`.
 *
 * Reads answer JSON. Writes answer JSON to the composer's own requests
 * (`Accept: application/json`) and go back with a toast for Inertia form
 * posts. Every lookup is inside the workspace in the URL; who may do what
 * is decided by the actions (App\Posts\PostAccess).
 */
class PostController extends Controller
{
    public function __construct(
        private PostPresenter $presenter,
        private PostValidator $validator,
    ) {}

    /**
     * What the composer needs before anything is written: the channels
     * with their limits, the workspace's timezone and the monthly allowance.
     */
    public function composer(Request $request, ConnectorRegistry $registry, ChannelContexts $contexts, Entitlements $entitlements, StartAfterPublish $afterPublish): JsonResponse
    {
        $team = $this->team($request);
        $access = $this->access($request, $team);
        $access->authorize($access->canView());

        $channels = Channel::query()->where('team_id', $team->id)->connected()->orderBy('position')->orderBy('created_at')->get();
        $plan = $entitlements->for($team);

        return response()->json([
            'timezone' => ScheduleTime::zone($team),
            'can' => ['draft' => $access->canDraft(), 'publish' => $access->canPublish()],
            'posts_per_month' => [
                'used' => $plan->used(Limit::PostsMonthly),
                'allowed' => $plan->limit(Limit::PostsMonthly),
                'remaining' => $plan->remaining(Limit::PostsMonthly),
            ],
            'max_thread_parts' => Post::MAX_CHAIN_PARTS + 1,
            'channels' => $channels->map(function (Channel $channel) use ($registry, $contexts, $afterPublish) {
                $publisher = $registry->has($channel->platform) ? $registry->publisher($channel->platform) : null;
                /** @var Manifest|null $manifest */
                $manifest = $registry->has($channel->platform) ? $registry->get($channel->platform)->manifest() : null;
                $limits = $publisher instanceof Publisher ? rescue(fn () => $publisher->channelLimits($contexts->for($channel)), [], false) : [];

                return [
                    ...PostPresenter::channel($channel),
                    'platform_name' => $manifest !== null ? $manifest->definition->name : $channel->platform,
                    // False = scheduling to it is refused (publishing is off or it needs a reconnect).
                    'can_publish' => $publisher !== null && $channel->status !== ChannelStatus::ReconnectRequired,
                    'features' => [
                        'thread' => $publisher !== null && ($manifest?->features['thread'] ?? false) === true,
                        // Which "after it is published" actions the platform can carry out.
                        'after_publish' => $afterPublish->supportFor($channel->platform),
                    ],
                    'post_types' => array_map(fn (PostType $type) => [
                        ...$type->toArray(),
                        'text_max' => isset($limits['text_max']) ? (int) $limits['text_max'] : $type->textMax,
                    ], $publisher === null || $manifest === null ? [] : $manifest->postTypes),
                    // What the composer asks per channel (a board, who can see it). Checked by the connector on save.
                    'options' => $publisher === null || $manifest === null ? [] : $manifest->toArray()['options'],
                ];
            })->values(),
        ]);
    }

    /**
     * The Plan list: filters, search, cursor pagination.
     */
    public function index(Request $request, PostQuery $query): JsonResponse
    {
        $team = $this->team($request);
        $access = $this->access($request, $team);
        $access->authorize($access->canView());

        $filters = $this->filters($request);

        $input = $request->validate([
            'limit' => ['sometimes', 'integer', 'min:1', 'max:100'],
            'order' => ['sometimes', Rule::in(['asc', 'desc'])],
            'cursor' => ['sometimes', 'nullable', 'string', 'max:2000'],
        ]);

        $page = $query->list($team, $filters, (int) ($input['limit'] ?? 30), $input['order'] ?? 'desc', $input['cursor'] ?? null);

        return response()->json([
            'data' => $this->presenter->many($page->items(), $access),
            'next_cursor' => $page->nextCursor()?->encode(),
            'prev_cursor' => $page->previousCursor()?->encode(),
            'counts' => $query->counts($team, $filters),
            'timezone' => $filters['timezone'],
        ]);
    }

    /**
     * The Plan calendar: every post from one day to another, in the
     * workspace's timezone, each with its local day and time.
     */
    public function calendar(Request $request, PostQuery $query): JsonResponse
    {
        $team = $this->team($request);
        $access = $this->access($request, $team);
        $access->authorize($access->canView());

        $range = $request->validate([
            'from' => ['required', 'date_format:Y-m-d'],
            'to' => ['required', 'date_format:Y-m-d', 'after_or_equal:from'],
        ]);

        abort_if(CarbonImmutable::parse($range['from'])->diffInDays(CarbonImmutable::parse($range['to'])) > 62, 422, 'A calendar range can be at most 62 days.');

        $filters = $this->filters($request);
        $timezone = $filters['timezone'];

        $posts = $query->calendar($team, $range['from'], $range['to'], $timezone, $filters);
        $truncated = $posts->count() > PostQuery::CALENDAR_LIMIT;
        $posts = $posts->take(PostQuery::CALENDAR_LIMIT);

        $data = $this->presenter->many($posts, $access);

        foreach ($posts->values() as $index => $post) {
            $local = ($post->scheduled_at ?? $post->published_at ?? $post->sort_at)?->setTimezone($timezone);

            $data[$index]['local_date'] = $local?->format('Y-m-d');
            $data[$index]['local_time'] = $local?->format('H:i');
        }

        return response()->json([
            'from' => $range['from'],
            'to' => $range['to'],
            'timezone' => $timezone,
            'truncated' => $truncated,
            'data' => $data,
        ]);
    }

    public function show(Request $request): JsonResponse
    {
        $team = $this->team($request);
        $access = $this->access($request, $team);
        $access->authorize($access->canView());

        $post = $this->post($request, $team);

        return response()->json([
            'post' => $this->presenter->one($post, $access),
            'validation' => $this->validator->validate($post)->toArray(),
        ]);
    }

    /**
     * Create a draft.
     */
    public function store(SavePostRequest $request, SavePost $action): JsonResponse|RedirectResponse
    {
        $team = $this->team($request);

        $post = $action->handle($request->user(), $team, $request->validated());

        return $this->saved($request, $post, $team, 'Draft saved.', Response::HTTP_CREATED);
    }

    /**
     * Save changes (autosave).
     */
    public function update(SavePostRequest $request, SavePost $action): JsonResponse|RedirectResponse
    {
        $team = $this->team($request);

        $post = $action->handle($request->user(), $team, $request->validated(), $this->post($request, $team));

        return $this->saved($request, $post, $team, 'Saved.');
    }

    /**
     * What is wrong with the post for each channel, and each channel's limits.
     * Always 200: problems are in the body.
     */
    public function validatePost(Request $request): JsonResponse
    {
        $team = $this->team($request);
        $access = $this->access($request, $team);
        $access->authorize($access->canView());

        return response()->json(['validation' => $this->validator->validate($this->post($request, $team))->toArray()]);
    }

    public function schedule(SchedulePostRequest $request, SchedulePost $action): JsonResponse|RedirectResponse
    {
        $team = $this->team($request);

        $post = $action->handle($request->user(), $this->post($request, $team), $request->validated('at'), $request->validated('timezone'));

        return $this->done($request, $post, $team, 'Post scheduled.');
    }

    public function reschedule(SchedulePostRequest $request, ReschedulePost $action): JsonResponse|RedirectResponse
    {
        $team = $this->team($request);

        $post = $action->handle($request->user(), $this->post($request, $team), $request->validated('at'), $request->validated('timezone'), $request->validated('target_id'));

        return $this->done($request, $post, $team, 'Post moved.');
    }

    public function publish(Request $request, PublishPostNow $action): JsonResponse|RedirectResponse
    {
        $team = $this->team($request);

        $post = $action->handle($request->user(), $this->post($request, $team));

        return $this->done($request, $post, $team, 'Publishing now.');
    }

    public function unschedule(Request $request, UnschedulePost $action): JsonResponse|RedirectResponse
    {
        $team = $this->team($request);

        $post = $action->handle($request->user(), $this->post($request, $team));

        return $this->done($request, $post, $team, 'Moved to drafts.');
    }

    public function duplicate(Request $request, DuplicatePost $action): JsonResponse|RedirectResponse
    {
        $team = $this->team($request);

        $copy = $action->handle($request->user(), $this->post($request, $team));

        return $this->done($request, $copy, $team, 'Duplicated as a new draft.', Response::HTTP_CREATED);
    }

    public function destroy(Request $request, DeletePost $action): Response|RedirectResponse
    {
        $team = $this->team($request);

        $action->handle($request->user(), $this->post($request, $team));

        if ($this->wantsJson($request)) {
            return response()->noContent();
        }

        Inertia::flash('toast', ['type' => 'success', 'message' => 'Post deleted.']);

        return back();
    }

    public function retry(Request $request, RetryTarget $action): JsonResponse|RedirectResponse
    {
        $team = $this->team($request);
        $post = $this->post($request, $team);

        return $this->done($request, $action->handle($request->user(), $post, $this->target($request, $team, $post)), $team, 'Trying again.');
    }

    /**
     * "Try again" on a first comment, repost or delete later that failed on
     * one channel. The post is out either way; only that action runs again.
     */
    public function retryAfterPublish(Request $request, RetryRun $action): JsonResponse|RedirectResponse
    {
        $team = $this->team($request);
        $post = $this->post($request, $team);
        $target = $this->target($request, $team, $post);

        $id = $request->route('run');
        abort_unless(is_string($id) && preg_match('/^[0-9a-f-]{36}$/i', $id) === 1, 404);

        $run = FlowRun::query()->where('team_id', $team->id)->with('flow.team')->findOrFail($id);

        // Only a run of this target, under the carrier of the composer's after-publish actions.
        abort_unless(AfterPublishOutcomes::targetId($run) === $target->id && $run->flow->recipe_key === StartAfterPublish::RECIPE, 404);

        $action->handle($request->user(), $run);

        return $this->done($request, $post, $team, 'Trying again.');
    }

    /**
     * @return array<string, mixed>
     */
    private function filters(Request $request): array
    {
        $input = $request->validate([
            'status' => ['sometimes', 'nullable'],
            'channel' => ['sometimes', 'nullable'],
            'author' => ['sometimes', 'nullable', 'integer'],
            'q' => ['sometimes', 'nullable', 'string', 'max:200'],
            'from' => ['sometimes', 'nullable', 'date_format:Y-m-d'],
            'to' => ['sometimes', 'nullable', 'date_format:Y-m-d'],
            'undated' => ['sometimes', 'nullable', 'boolean'],
            'timezone' => ['sometimes', 'nullable', 'timezone:all'],
        ]);

        // Lists arrive as "a,b" or as a[]=a&a[]=b.
        $list = fn (mixed $value): array => array_values(array_filter(is_array($value) ? $value : explode(',', (string) $value), fn ($item) => is_string($item) && $item !== ''));

        return [
            'status' => $list($input['status'] ?? null),
            'channel' => array_values(array_filter($list($input['channel'] ?? null), fn (string $id) => preg_match('/^[0-9a-f-]{36}$/i', $id) === 1)),
            'author' => $input['author'] ?? null,
            'q' => $input['q'] ?? null,
            'from' => $input['from'] ?? null,
            'to' => $input['to'] ?? null,
            'undated' => (bool) ($input['undated'] ?? false),
            'timezone' => ScheduleTime::zone($this->team($request), $input['timezone'] ?? null),
        ];
    }

    private function saved(Request $request, Post $post, Team $team, string $message, int $status = Response::HTTP_OK): JsonResponse|RedirectResponse
    {
        if (! $this->wantsJson($request)) {
            Inertia::flash('toast', ['type' => 'success', 'message' => $message]);

            return back();
        }

        $post->unsetRelations();

        return response()->json([
            'post' => $this->presenter->one($post, $this->access($request, $team)),
            'validation' => $this->validator->validate($post)->toArray(),
        ], $status);
    }

    private function done(Request $request, Post $post, Team $team, string $message, int $status = Response::HTTP_OK): JsonResponse|RedirectResponse
    {
        if (! $this->wantsJson($request)) {
            Inertia::flash('toast', ['type' => 'success', 'message' => $message]);

            return back();
        }

        $post->unsetRelations();

        return response()->json(['post' => $this->presenter->one($post, $this->access($request, $team))], $status);
    }

    private function wantsJson(Request $request): bool
    {
        return ! $request->hasHeader('X-Inertia') && $request->expectsJson();
    }

    private function access(Request $request, Team $team): PostAccess
    {
        return PostAccess::for($request->user(), $team);
    }

    private function team(Request $request): Team
    {
        // EnsureTeamMembership has made the workspace in the URL the current one.
        return $request->user()->currentTeam ?? abort(403);
    }

    /**
     * The target in the URL, looked up inside the post.
     */
    private function target(Request $request, Team $team, Post $post): PostTarget
    {
        $id = $request->route('target');
        abort_unless(is_string($id) && preg_match('/^[0-9a-f-]{36}$/i', $id) === 1, 404);

        return PostTarget::query()->where('team_id', $team->id)->where('post_id', $post->id)->findOrFail($id);
    }

    /**
     * The post in the URL, looked up inside the current workspace. Never by
     * route model binding, so no lookup can skip the workspace.
     */
    private function post(Request $request, Team $team): Post
    {
        $id = $request->route('post');
        abort_unless(is_string($id) && preg_match('/^[0-9a-f-]{36}$/i', $id) === 1, 404);

        return Post::query()->where('team_id', $team->id)->findOrFail($id);
    }
}
