<?php

namespace App\Http\Controllers\Inbox;

use App\Actions\Inbox\SaveSavedReply;
use App\Enums\TeamPermission;
use App\Http\Controllers\Controller;
use App\Http\Controllers\Inbox\Concerns\ResolvesInbox;
use App\Inbox\InboxPresenter;
use App\Inbox\InboxProblem;
use App\Models\SavedReply;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

/**
 * The workspace's saved replies, as JSON for the reply box. Everyone who
 * sees the inbox can read them; managing them is `saved-reply:manage`.
 */
class SavedReplyController extends Controller
{
    use ResolvesInbox;

    public function index(Request $request): JsonResponse
    {
        Gate::authorize('workspace', TeamPermission::ViewInbox);

        $team = $this->entitledTeam($request);

        return response()->json([
            'data' => SavedReply::query()
                ->where('team_id', $team->id)
                ->orderBy('title')
                ->get()
                ->map(fn (SavedReply $reply) => InboxPresenter::savedReply($reply))
                ->all(),
        ]);
    }

    public function store(Request $request, SaveSavedReply $action): JsonResponse
    {
        return $this->save($request, $action, null);
    }

    public function update(Request $request, SaveSavedReply $action): JsonResponse
    {
        Gate::authorize('workspace', TeamPermission::ManageSavedReplies);

        return $this->save($request, $action, $this->savedReply($request, $this->entitledTeam($request)));
    }

    public function destroy(Request $request, SaveSavedReply $action): JsonResponse
    {
        Gate::authorize('workspace', TeamPermission::ManageSavedReplies);

        $action->delete($this->savedReply($request, $this->entitledTeam($request)), $request->user());

        return response()->json(null, 204);
    }

    private function save(Request $request, SaveSavedReply $action, ?SavedReply $reply): JsonResponse
    {
        Gate::authorize('workspace', TeamPermission::ManageSavedReplies);

        $team = $this->entitledTeam($request);

        $data = $request->validate([
            'title' => ['required', 'string', 'max:'.SaveSavedReply::MAX_TITLE],
            'body' => ['required', 'string', 'max:'.SaveSavedReply::MAX_BODY],
        ]);

        try {
            $saved = $action->handle($team, $request->user(), $data['title'], $data['body'], $reply);
        } catch (InboxProblem $problem) {
            return $this->problem($problem);
        }

        return response()->json(['data' => InboxPresenter::savedReply($saved)], $reply === null ? 201 : 200);
    }
}
