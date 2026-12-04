<?php

namespace App\Actions\Inbox;

use App\Audit\Audit;
use App\Enums\TeamPermission;
use App\Inbox\InboxProblem;
use App\Inbox\ThreadStatus;
use App\Models\InboxThread;
use App\Models\User;
use App\Webhooks\WebhookEvents;
use Carbon\CarbonImmutable;
use DateTimeInterface;

/**
 * Assign a conversation, change its status (open, done) and snooze it. See
 * the product spec section 6:
 *
 *   - `inbox:assign`       anyone to anything, any status,
 *   - `inbox:assign-self`  take an unassigned conversation or give your own
 *                          back, and change the status of (or snooze) your own.
 *
 * A snoozed conversation stays `open` and is left out of the Open list
 * until its time (App\Inbox\ThreadQueries). Marking it done, opening it
 * again, or a new message from the person ends the snooze early.
 *
 * Every change is announced as the `thread.updated` webhook.
 */
class UpdateThread
{
    public const KEEP = 'keep';

    /** The longest a conversation can be put away. */
    public const MAX_SNOOZE_DAYS = 366;

    public function __construct(private WebhookEvents $webhooks) {}

    /**
     * @param  int|string|null  $assigneeId  A member's user ID, null to unassign, or KEEP.
     * @param  DateTimeInterface|string|null  $snoozeUntil  When the conversation comes back, null to end a snooze now, or KEEP.
     *
     * @throws InboxProblem
     */
    public function handle(
        InboxThread $thread,
        User $by,
        ?ThreadStatus $status = null,
        int|string|null $assigneeId = self::KEEP,
        DateTimeInterface|string|null $snoozeUntil = self::KEEP,
    ): InboxThread {
        $team = $thread->team;
        $any = $by->hasTeamPermission($team, TeamPermission::AssignInbox);
        $own = $by->hasTeamPermission($team, TeamPermission::AssignInboxToSelf);

        if (! $any && ! $own) {
            throw InboxProblem::forbidden();
        }

        $changes = [];

        if ($assigneeId !== self::KEEP && $assigneeId !== $thread->assignee_id) {
            $assigneeId = $assigneeId === null ? null : (int) $assigneeId;

            if (! $any) {
                $takes = $assigneeId === $by->id && $thread->assignee_id === null;
                $gives = $assigneeId === null && $thread->assignee_id === $by->id;

                if (! $takes && ! $gives) {
                    throw InboxProblem::forbidden('Your role can only take a conversation nobody has, or give your own back.');
                }
            }

            if ($assigneeId !== null) {
                $assignee = $team->members()->where('users.id', $assigneeId)->first();

                if ($assignee === null || ! $assignee->hasTeamPermission($team, TeamPermission::ViewInbox)) {
                    throw new InboxProblem('unknown_reference', 'That person is not a member of this workspace.');
                }
            }

            if ($assigneeId !== $thread->assignee_id) {
                $changes['assignee_id'] = $assigneeId;
            }
        }

        // After a hand-over in the same request, the conversation is "yours" by the new assignee.
        $mine = (array_key_exists('assignee_id', $changes) ? $changes['assignee_id'] : $thread->assignee_id) === $by->id;
        $wasSnoozed = $thread->snoozed_until !== null;

        if ($status !== null && ($status !== $thread->status || ($status === ThreadStatus::Open && $wasSnoozed && $snoozeUntil === self::KEEP))) {
            if (! $any && ! $mine) {
                throw InboxProblem::forbidden('Your role can only change the status of conversations assigned to you.');
            }

            if ($status !== $thread->status) {
                $changes['status'] = $status;
            }

            // Done, or opened again by hand: either way it is no longer waiting for its time.
            if ($wasSnoozed) {
                $changes['snoozed_until'] = null;
            }
        }

        if ($snoozeUntil !== self::KEEP) {
            $until = $snoozeUntil === null ? null : self::moment($snoozeUntil);

            if (! $any && ! $mine) {
                throw InboxProblem::forbidden('Your role can only snooze conversations assigned to you.');
            }

            if ($until !== null) {
                if (($changes['status'] ?? $thread->status) === ThreadStatus::Done) {
                    throw new InboxProblem('invalid_state', 'A conversation that is done cannot be snoozed. Open it again first.');
                }

                if (! $until->isFuture() || $until->greaterThan(CarbonImmutable::now()->addDays(self::MAX_SNOOZE_DAYS))) {
                    throw new InboxProblem('invalid_time', 'Pick a time in the future, at most a year from now.');
                }
            }

            if ($until === null) {
                if ($wasSnoozed) {
                    $changes['snoozed_until'] = null;
                }
            } elseif ($thread->snoozed_until === null || ! $thread->snoozed_until->equalTo($until)) {
                $changes['snoozed_until'] = $until;
            } else {
                unset($changes['snoozed_until']);
            }
        }

        if ($changes === []) {
            return $thread;
        }

        $before = self::state($thread);

        // Done and snoozed both mean "seen, nothing to do right now".
        if (($changes['status'] ?? null) === ThreadStatus::Done || ($changes['snoozed_until'] ?? null) !== null) {
            $changes['unread_count'] = 0;
        }

        if (array_key_exists('snoozed_until', $changes)) {
            $changes['snoozed_by'] = $changes['snoozed_until'] === null ? null : $by->id;
        }

        $thread->forceFill($changes)->save();
        $thread->unsetRelation('assignee');

        $after = self::state($thread);

        if ($before['assignee_id'] !== $after['assignee_id']) {
            Audit::record('inbox.thread.assigned', $thread, ['before' => $before['assignee_id'], 'after' => $after['assignee_id']], $team, actor: $by);
        }

        if ($before['status'] !== $after['status']) {
            Audit::record('inbox.thread.status_changed', $thread, ['before' => $before['status'], 'after' => $after['status']], $team, actor: $by);
        }

        if ($before['snoozed_until'] !== $after['snoozed_until']) {
            Audit::record('inbox.thread.snoozed', $thread, ['before' => $before['snoozed_until'], 'after' => $after['snoozed_until']], $team, actor: $by);
        }

        $changed = [];

        foreach (['status' => 'status', 'assignee_id' => 'assignee_member_id', 'snoozed_until' => 'snoozed_until'] as $key => $name) {
            if ($before[$key] !== $after[$key]) {
                $changed[$name] = ['from' => $before[$key], 'to' => $after[$key]];
            }
        }

        if ($changed !== []) {
            $this->webhooks->threadUpdated($thread, $changed);
        }

        return $thread;
    }

    /**
     * What the outside world is told about: the status, the owner, and the
     * time a snooze ends (null once it is over).
     *
     * @return array{status: string, assignee_id: int|null, snoozed_until: string|null}
     */
    private static function state(InboxThread $thread): array
    {
        return [
            'status' => $thread->status->value,
            'assignee_id' => $thread->assignee_id,
            'snoozed_until' => $thread->isSnoozed() && $thread->snoozed_until !== null
                ? CarbonImmutable::instance($thread->snoozed_until)->utc()->format('Y-m-d\TH:i:s\Z')
                : null,
        ];
    }

    /**
     * @throws InboxProblem
     */
    private static function moment(DateTimeInterface|string $value): CarbonImmutable
    {
        try {
            return $value instanceof DateTimeInterface
                ? CarbonImmutable::instance($value)->utc()
                : CarbonImmutable::parse($value)->utc();
        } catch (\Throwable) {
            throw new InboxProblem('invalid_time', 'That is not a time Zenister can read.');
        }
    }
}
