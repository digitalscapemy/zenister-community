<?php

namespace App\Http\Controllers\Posts;

use App\Actions\Posts\QueuePost;
use App\Actions\Series\StartSeries;
use App\Actions\Series\StopSeries;
use App\Actions\Series\UpdateSeries;
use App\Http\Controllers\Controller;
use App\Models\Post;
use App\Models\PostSeries;
use App\Models\Team;
use App\Posts\PostAccess;
use App\Posts\PostPresenter;
use App\Posts\SeriesInput;
use App\Posts\SeriesPresenter;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * The two ways of timing a post besides "now" and "at a time": the queue
 * ("Add to queue") and repeating (a series). JSON for the composer and the
 * Plan screen. Every lookup is inside the workspace in the URL; who may do
 * what is decided by the actions.
 */
class SeriesController extends Controller
{
    public function __construct(private PostPresenter $presenter) {}

    /**
     * "Add to queue": each channel of the post takes its next free slot.
     */
    public function queue(Request $request, QueuePost $action): JsonResponse
    {
        $team = $this->team($request);

        $input = $request->validate(['target_id' => ['sometimes', 'nullable', 'uuid']]);

        $post = $action->handle($request->user(), $this->post($request, $team), $input['target_id'] ?? null);
        $post->unsetRelations();

        return response()->json(['post' => $this->presenter->one($post, PostAccess::for($request->user(), $team))]);
    }

    /**
     * Schedule the post and make it repeat. The post becomes the first
     * occurrence of a new series.
     */
    public function store(Request $request, StartSeries $action): JsonResponse
    {
        $team = $this->team($request);

        $input = $request->validate([
            'at' => ['required', 'string', 'max:40'],
            'timezone' => ['sometimes', 'nullable', 'timezone:all'],
            'repeat' => ['required', 'array'],
            ...SeriesInput::rules('repeat.', true),
            // "Next free slot": only the day of `at` counts, each occurrence takes a queue slot.
            'queue' => ['sometimes', 'boolean'],
        ]);

        $post = $this->post($request, $team);
        $series = $action->handle($request->user(), $post, $input['at'], $input['timezone'] ?? null, $input['repeat'], (bool) ($input['queue'] ?? false));
        $access = PostAccess::for($request->user(), $team);

        return response()->json([
            'post' => $this->presenter->one($post->refresh()->unsetRelations(), $access),
            'series' => SeriesPresenter::one($series, $access),
        ], 201);
    }

    public function show(Request $request): JsonResponse
    {
        $team = $this->team($request);
        $access = PostAccess::for($request->user(), $team);
        $access->authorize($access->canView());

        return response()->json(['series' => SeriesPresenter::one($this->series($request, $team), $access)]);
    }

    /**
     * Change the series from now on: its rule, its time, its content, or
     * pause and resume it.
     */
    public function update(Request $request, UpdateSeries $action): JsonResponse
    {
        $team = $this->team($request);

        $input = $request->validate([
            ...SeriesInput::rules('', false),
            'time' => ['sometimes', 'string', 'regex:/^([01]\d|2[0-3]):[0-5]\d$/'],
            'uses_queue' => ['sometimes', 'boolean'],
            'from_post_id' => ['sometimes', 'nullable', 'uuid'],
            'status' => ['sometimes', Rule::in([PostSeries::ACTIVE, PostSeries::PAUSED])],
        ]);

        $series = $action->handle($request->user(), $this->series($request, $team), $input);

        return response()->json(['series' => SeriesPresenter::one($series, PostAccess::for($request->user(), $team))]);
    }

    /**
     * Stop the series: its future occurrences that have not gone out are deleted.
     */
    public function destroy(Request $request, StopSeries $action): JsonResponse
    {
        $team = $this->team($request);

        $series = $action->handle($request->user(), $this->series($request, $team));

        return response()->json(['series' => SeriesPresenter::one($series, PostAccess::for($request->user(), $team))]);
    }

    private function team(Request $request): Team
    {
        // EnsureTeamMembership has made the workspace in the URL the current one.
        return $request->user()->currentTeam ?? abort(403);
    }

    /**
     * The post in the URL, looked up inside the current workspace.
     */
    private function post(Request $request, Team $team): Post
    {
        $id = $request->route('post');
        abort_unless(is_string($id) && preg_match('/^[0-9a-f-]{36}$/i', $id) === 1, 404);

        return Post::query()->where('team_id', $team->id)->findOrFail($id);
    }

    /**
     * The series in the URL, looked up inside the current workspace.
     */
    private function series(Request $request, Team $team): PostSeries
    {
        $id = $request->route('series');
        abort_unless(is_string($id) && preg_match('/^[0-9a-f-]{36}$/i', $id) === 1, 404);

        return PostSeries::query()->where('team_id', $team->id)->findOrFail($id);
    }
}
