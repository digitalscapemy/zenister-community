<?php

namespace App\Http\Controllers\Inbox\Concerns;

use App\Entitlements\Entitlements;
use App\Entitlements\Feature;
use App\Exceptions\FeatureNotInPlan;
use App\Inbox\InboxProblem;
use App\Models\InboxMessage;
use App\Models\InboxThread;
use App\Models\SavedReply;
use App\Models\Team;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * What every inbox controller needs: the current workspace, the plan
 * check, and records looked up inside that workspace only (never by route
 * model binding).
 */
trait ResolvesInbox
{
    private function team(Request $request): Team
    {
        // EnsureTeamMembership has made the workspace in the URL the current one.
        return $request->user()->currentTeam ?? abort(403);
    }

    /**
     * The workspace, once its plan is known to include the inbox.
     *
     * @throws FeatureNotInPlan
     */
    private function entitledTeam(Request $request): Team
    {
        $team = $this->team($request);

        app(Entitlements::class)->for($team)->ensureFeature(Feature::Inbox);

        return $team;
    }

    private function thread(Request $request, Team $team): InboxThread
    {
        return InboxThread::query()
            ->where('team_id', $team->id)
            ->with(['channel', 'assignee'])
            ->findOrFail($this->uuid($request, 'thread'));
    }

    private function message(Request $request, InboxThread $thread): InboxMessage
    {
        return InboxMessage::query()
            ->where('thread_id', $thread->id)
            ->findOrFail($this->uuid($request, 'message'))
            ->setRelation('thread', $thread);
    }

    private function savedReply(Request $request, Team $team): SavedReply
    {
        return SavedReply::query()
            ->where('team_id', $team->id)
            ->findOrFail($this->uuid($request, 'reply'));
    }

    private function uuid(Request $request, string $parameter): string
    {
        $id = $request->route($parameter);

        abort_unless(is_string($id) && preg_match('/^[0-9a-f-]{36}$/i', $id) === 1, 404);

        return $id;
    }

    private function problem(InboxProblem $problem): JsonResponse
    {
        return response()->json(['message' => $problem->getMessage(), 'code' => $problem->problem], $problem->status);
    }
}
