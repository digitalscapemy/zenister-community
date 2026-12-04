<?php

namespace App\Http\Controllers\Inbox;

use App\Actions\Inbox\ActOnMessage;
use App\Actions\Inbox\AddThreadNote;
use App\Actions\Inbox\ReplyToThread;
use App\Actions\Inbox\RetryReply;
use App\Connectors\Inbox\InboxAction;
use App\Enums\TeamPermission;
use App\Http\Controllers\Controller;
use App\Http\Controllers\Inbox\Concerns\ResolvesInbox;
use App\Inbox\InboxPresenter;
use App\Inbox\InboxProblem;
use App\Models\SavedReply;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;

/**
 * What is written into a conversation, as JSON: a reply to the platform,
 * an internal note, a retry, and the actions on one message (like, hide,
 * delete).
 */
class ThreadMessageController extends Controller
{
    use ResolvesInbox;

    /**
     * Reply on the platform: `{ text, mark_done?, saved_reply_id? }`.
     * Answers at once with the reply as "sending"; a job sends it.
     */
    public function reply(Request $request, ReplyToThread $action, InboxPresenter $presenter): JsonResponse
    {
        Gate::authorize('workspace', TeamPermission::ReplyInbox);

        $team = $this->entitledTeam($request);
        $thread = $this->thread($request, $team);

        $data = $request->validate([
            'text' => ['required', 'string', 'max:10000'],
            'mark_done' => ['sometimes', 'boolean'],
            'saved_reply_id' => ['sometimes', 'nullable', 'uuid'],
        ]);

        $saved = isset($data['saved_reply_id'])
            ? SavedReply::query()->where('team_id', $team->id)->whereKey($data['saved_reply_id'])->first()
            : null;

        try {
            $message = $action->handle($thread, $data['text'], $request->user(), (bool) ($data['mark_done'] ?? false), $saved);
        } catch (InboxProblem $problem) {
            return $this->problem($problem);
        }

        // The job may have run already (sync queue): show what is true now.
        $message->refresh()->setRelation('sender', $request->user());

        return response()->json([
            'message' => $presenter->message($thread, $message),
            'thread' => $presenter->detail($thread->refresh()->load(['channel', 'assignee', 'postTarget'])),
        ], 201);
    }

    /**
     * An internal note: `{ text }`. Never sent to a platform.
     */
    public function note(Request $request, AddThreadNote $action, InboxPresenter $presenter): JsonResponse
    {
        Gate::authorize('workspace', TeamPermission::WriteInboxNotes);

        $team = $this->entitledTeam($request);
        $thread = $this->thread($request, $team);

        $data = $request->validate(['text' => ['required', 'string', 'max:'.AddThreadNote::MAX_LENGTH]]);

        try {
            $note = $action->handle($thread, $request->user(), $data['text']);
        } catch (InboxProblem $problem) {
            return $this->problem($problem);
        }

        return response()->json(['message' => $presenter->note($note)], 201);
    }

    /**
     * Send a failed reply again.
     */
    public function retry(Request $request, RetryReply $action, InboxPresenter $presenter): JsonResponse
    {
        Gate::authorize('workspace', TeamPermission::ReplyInbox);

        $team = $this->entitledTeam($request);
        $thread = $this->thread($request, $team);
        $message = $this->message($request, $thread);

        try {
            $message = $action->handle($message);
        } catch (InboxProblem $problem) {
            return $this->problem($problem);
        }

        return response()->json(['message' => $presenter->message($thread, $message->refresh()->load('sender'))]);
    }

    /**
     * Like, hide or delete one message on the platform: `{ action }`.
     */
    public function act(Request $request, ActOnMessage $action, InboxPresenter $presenter): JsonResponse
    {
        Gate::authorize('workspace', TeamPermission::ReplyInbox);

        $team = $this->entitledTeam($request);
        $thread = $this->thread($request, $team);
        $message = $this->message($request, $thread);

        $data = $request->validate(['action' => ['required', Rule::enum(InboxAction::class)]]);

        try {
            $message = $action->handle($thread, $message, InboxAction::from($data['action']));
        } catch (InboxProblem $problem) {
            return $this->problem($problem);
        }

        return response()->json(['message' => $presenter->message($thread, $message->refresh()->load('sender'))]);
    }
}
