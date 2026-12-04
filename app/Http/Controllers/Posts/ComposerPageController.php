<?php

namespace App\Http\Controllers\Posts;

use App\Http\Controllers\Controller;
use App\Models\Post;
use App\Models\Team;
use App\Posts\PostAccess;
use App\Posts\ScheduleTime;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/**
 * The two full-screen composer pages. They only open the screen: the
 * composer reads and writes through the JSON of PostController.
 */
class ComposerPageController extends Controller
{
    /**
     * A new post. `?date=YYYY-MM-DD` (a day picked on the calendar) and
     * `?channel={id}` (a channel picked on Channels) start it filled in.
     */
    public function create(Request $request): Response
    {
        $team = $this->team($request);
        $access = PostAccess::for($request->user(), $team);
        $access->authorize($access->canDraft());

        $date = $request->query('date');
        $channel = $request->query('channel');

        return Inertia::render('posts/composer', [
            'postId' => null,
            'timezone' => ScheduleTime::zone($team),
            'prefill' => [
                // Anything that is not a day or an ID is ignored, not refused.
                'date' => is_string($date) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $date) === 1 ? $date : null,
                'channel' => is_string($channel) && preg_match('/^[0-9a-f-]{36}$/i', $channel) === 1 ? $channel : null,
            ],
        ]);
    }

    /**
     * An existing post. Whoever may see posts may open it; what they may
     * change comes with the post (`can`).
     */
    public function edit(Request $request): Response
    {
        $team = $this->team($request);
        $access = PostAccess::for($request->user(), $team);
        $access->authorize($access->canView());

        $id = $request->route('post');
        abort_unless(is_string($id) && preg_match('/^[0-9a-f-]{36}$/i', $id) === 1, 404);

        $post = Post::query()->where('team_id', $team->id)->findOrFail($id);

        return Inertia::render('posts/composer', [
            'postId' => $post->id,
            'timezone' => ScheduleTime::zone($team),
            'prefill' => ['date' => null, 'channel' => null],
        ]);
    }

    private function team(Request $request): Team
    {
        // EnsureTeamMembership has made the workspace in the URL the current one.
        return $request->user()->currentTeam ?? abort(403);
    }
}
