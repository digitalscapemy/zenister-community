<?php

namespace App\Actions\Inbox;

use App\Inbox\InboxProblem;
use App\Inbox\ThreadStatus;
use App\Models\InboxThread;
use App\Models\Team;
use App\Models\User;
use DateTimeInterface;

/**
 * One action on many conversations at once: mark done, open again, assign,
 * mark read, snooze. Each conversation goes through the same action a
 * single change does (UpdateThread, MarkThreadsRead), so the rules of a
 * role are the same either way, and each change is audited and announced
 * on its own.
 *
 * A conversation the member may not change does not stop the rest: it is
 * reported back with the reason.
 */
class BulkUpdateThreads
{
    public const DONE = 'done';

    public const OPEN = 'open';

    public const ASSIGN = 'assign';

    public const READ = 'read';

    public const SNOOZE = 'snooze';

    public const ACTIONS = [self::DONE, self::OPEN, self::ASSIGN, self::READ, self::SNOOZE];

    /** Most conversations in one request. */
    public const MAX = 100;

    public function __construct(
        private UpdateThread $update,
        private MarkThreadsRead $read,
    ) {}

    /**
     * @param  array<int, mixed>  $threadIds  IDs of conversations; ones that are not in the workspace are ignored.
     * @param  string  $action  One of ACTIONS.
     * @param  int|null  $assigneeId  For `assign`: a member's user ID, or null to unassign.
     * @param  DateTimeInterface|string|null  $snoozeUntil  For `snooze`: when the conversations come back, or null to end the snooze now.
     * @return array{updated: list<string>, failed: array<string, string>} The IDs that were handled, and for the others why not.
     *
     * @throws InboxProblem when the action is unknown or too many conversations are named
     */
    public function handle(Team $team, User $by, array $threadIds, string $action, ?int $assigneeId = null, DateTimeInterface|string|null $snoozeUntil = null): array
    {
        if (! in_array($action, self::ACTIONS, true)) {
            throw new InboxProblem('validation_failed', 'Unknown action.');
        }

        $threadIds = array_values(array_unique(array_filter($threadIds, fn ($id) => is_string($id) && preg_match('/^[0-9a-f-]{36}$/i', $id) === 1)));

        if (count($threadIds) > self::MAX) {
            throw new InboxProblem('validation_failed', 'Pick at most '.self::MAX.' conversations at a time.');
        }

        $threads = InboxThread::query()
            ->where('team_id', $team->id)
            ->whereIn('id', $threadIds)
            ->with(['channel', 'assignee'])
            ->get()
            ->each(fn (InboxThread $thread) => $thread->setRelation('team', $team));

        if ($action === self::READ) {
            $ids = array_values($threads->map(fn (InboxThread $thread) => $thread->id)->all());

            $this->read->handle($team, $by, $ids);

            return ['updated' => $ids, 'failed' => []];
        }

        $updated = [];
        $failed = [];

        foreach ($threads as $thread) {
            try {
                match ($action) {
                    self::DONE => $this->update->handle($thread, $by, ThreadStatus::Done),
                    self::OPEN => $this->update->handle($thread, $by, ThreadStatus::Open),
                    self::ASSIGN => $this->update->handle($thread, $by, null, $assigneeId),
                    default => $this->update->handle($thread, $by, null, UpdateThread::KEEP, $snoozeUntil),
                };

                $updated[] = $thread->id;
            } catch (InboxProblem $problem) {
                $failed[$thread->id] = $problem->getMessage();
            }
        }

        return ['updated' => $updated, 'failed' => $failed];
    }
}
