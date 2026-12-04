<?php

namespace App\Http\Controllers\Inbox;

use App\Actions\Inbox\BulkUpdateThreads;
use App\Actions\Inbox\ListThreads;
use App\Actions\Inbox\MarkThreadsRead;
use App\Actions\Inbox\QueueInboxSyncs;
use App\Actions\Inbox\UpdateThread;
use App\Enums\TeamPermission;
use App\Http\Controllers\Controller;
use App\Http\Controllers\Inbox\Concerns\ResolvesInbox;
use App\Inbox\InboxPresenter;
use App\Inbox\InboxProblem;
use App\Inbox\ThreadActions;
use App\Inbox\ThreadQueries;
use App\Inbox\ThreadStatus;
use App\Models\InboxMessage;
use App\Models\InboxNote;
use App\Models\InboxSyncState;
use App\Models\InboxThread;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

/**
 * The inbox's threads as JSON, for the Inbox screen: the list, one
 * conversation with its messages and notes, assign, status and snooze, mark
 * read, the same for many conversations at once, and "Refresh". What may be
 * done is decided in App\Actions\Inbox.
 */
class ThreadController extends Controller
{
    use ResolvesInbox;

    /** Most messages of a conversation sent in one answer (the newest). */
    private const MESSAGES_SHOWN = 200;

    public function index(Request $request, ListThreads $list, InboxPresenter $presenter): JsonResponse
    {
        Gate::authorize('workspace', TeamPermission::ViewInbox);

        $team = $this->entitledTeam($request);

        $page = $list->handle($team, $request->user(), [
            'kind' => $request->query('kind'),
            'status' => $request->query('status'),
            'channel' => $request->query('channel'),
            'assignee' => $request->query('assignee'),
            'unread' => $request->boolean('unread'),
            'q' => is_string($request->query('q')) ? $request->query('q') : null,
            'before' => $request->query('before'),
        ]);

        // The oldest of the newest pulls: "checked 4 minutes ago".
        $checkedAt = InboxSyncState::query()
            ->whereIn('channel_id', fn ($query) => $query->select('id')->from('channels')->where('team_id', $team->id)->whereNull('disconnected_at'))
            ->where('stream', '!=', InboxSyncState::WEBHOOK)
            ->whereNotNull('last_synced_at')
            ->min('last_synced_at');

        return response()->json([
            'data' => $page['threads']->map(fn (InboxThread $thread) => $presenter->thread($thread))->all(),
            'next' => $page['next'],
            'counts' => $list->counts($team, $request->user()),
            'checked_at' => is_string($checkedAt) ? CarbonImmutable::parse($checkedAt, 'UTC')->toIso8601String() : null,
        ]);
    }

    /**
     * One conversation: its details and, in one stream, its messages and
     * the team's notes, oldest first.
     */
    public function show(Request $request, InboxPresenter $presenter, ThreadActions $actions): JsonResponse
    {
        Gate::authorize('workspace', TeamPermission::ViewInbox);

        $team = $this->entitledTeam($request);
        $thread = $this->thread($request, $team);
        $thread->load('postTarget');

        $allowed = $actions->forThread($thread);

        $messages = InboxMessage::query()
            ->where('thread_id', $thread->id)
            ->with('sender')
            ->latest('sent_at')
            ->latest('id')
            ->limit(self::MESSAGES_SHOWN)
            ->get()
            ->map(fn (InboxMessage $message) => $presenter->message($thread, $message, $allowed));

        $notes = InboxNote::query()
            ->where('thread_id', $thread->id)
            ->with('author')
            ->latest()
            ->limit(self::MESSAGES_SHOWN)
            ->get()
            ->map(fn (InboxNote $note) => $presenter->note($note));

        return response()->json([
            'thread' => $presenter->detail($thread),
            'messages' => $messages->concat($notes)->sortBy('sent_at')->values()->all(),
            // How many conversations this person has had with the channels of the workspace.
            'participant_threads' => $thread->participant_external_id === null ? 1 : InboxThread::query()
                ->where('team_id', $team->id)
                ->where('platform', $thread->platform)
                ->where('participant_external_id', $thread->participant_external_id)
                ->count(),
        ]);
    }

    /**
     * Assign, status and snooze in one request:
     * `{ status?, assignee_id?, snoozed_until? }`. `snoozed_until` is a
     * time (the conversation leaves Open until then) or null (it comes back
     * now).
     */
    public function update(Request $request, UpdateThread $action, InboxPresenter $presenter): JsonResponse
    {
        Gate::authorize('workspace', TeamPermission::ViewInbox);

        $team = $this->entitledTeam($request);
        $thread = $this->thread($request, $team);

        $data = $request->validate([
            'status' => ['sometimes', 'string', 'in:open,done'],
            'assignee_id' => ['sometimes', 'nullable', 'integer'],
            'snoozed_until' => ['sometimes', 'nullable', 'date'],
        ]);

        try {
            $thread = $action->handle(
                $thread,
                $request->user(),
                isset($data['status']) ? ThreadStatus::from($data['status']) : null,
                array_key_exists('assignee_id', $data) ? ($data['assignee_id'] === null ? null : (int) $data['assignee_id']) : UpdateThread::KEEP,
                array_key_exists('snoozed_until', $data) ? $data['snoozed_until'] : UpdateThread::KEEP,
            );
        } catch (InboxProblem $problem) {
            return $this->problem($problem);
        }

        return response()->json(['thread' => $presenter->detail($thread->load(['assignee', 'postTarget']))]);
    }

    /**
     * Opening a conversation reads it, for the whole team. Only for people
     * who work in the inbox: someone who may only look does not clear it.
     */
    public function read(Request $request, MarkThreadsRead $action): JsonResponse
    {
        Gate::authorize('workspace', TeamPermission::ViewInbox);

        $team = $this->entitledTeam($request);
        $thread = $this->thread($request, $team);

        $action->handle($team, $request->user(), [$thread->id]);

        return response()->json(['ok' => true, 'unread' => ThreadQueries::unreadCount($team->id)]);
    }

    /**
     * One action on the selected conversations:
     * `{ ids: [...], action: done | open | assign | read | snooze, assignee_id?, snoozed_until? }`.
     * Answers with the conversations as they are now, and for the ones that
     * could not be changed, why.
     */
    public function bulk(Request $request, BulkUpdateThreads $action, InboxPresenter $presenter): JsonResponse
    {
        Gate::authorize('workspace', TeamPermission::ViewInbox);

        $team = $this->entitledTeam($request);

        $data = $request->validate([
            'ids' => ['required', 'array', 'min:1', 'max:'.BulkUpdateThreads::MAX],
            'ids.*' => ['string', 'uuid'],
            'action' => ['required', 'string', 'in:'.implode(',', BulkUpdateThreads::ACTIONS)],
            'assignee_id' => ['present_if:action,'.BulkUpdateThreads::ASSIGN, 'nullable', 'integer'],
            'snoozed_until' => ['present_if:action,'.BulkUpdateThreads::SNOOZE, 'nullable', 'date'],
        ]);

        try {
            $result = $action->handle(
                $team,
                $request->user(),
                array_values($data['ids']),
                $data['action'],
                isset($data['assignee_id']) ? (int) $data['assignee_id'] : null,
                $data['snoozed_until'] ?? null,
            );
        } catch (InboxProblem $problem) {
            return $this->problem($problem);
        }

        $threads = InboxThread::query()
            ->where('team_id', $team->id)
            ->whereIn('id', $result['updated'])
            ->with(['channel', 'assignee'])
            ->get();

        return response()->json([
            'data' => $threads->map(fn (InboxThread $thread) => $presenter->thread($thread))->all(),
            'failed' => (object) $result['failed'],
            'counts' => app(ListThreads::class)->counts($team, $request->user()),
        ]);
    }

    /**
     * "Refresh": ask every channel of the workspace again now, without
     * waiting for its turn.
     */
    public function sync(Request $request, QueueInboxSyncs $queue): JsonResponse
    {
        Gate::authorize('workspace', TeamPermission::ViewInbox);

        return response()->json(['queued' => $queue->handle($this->entitledTeam($request), force: true)]);
    }
}
