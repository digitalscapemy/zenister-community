<?php

namespace App\Actions\Inbox;

use App\Inbox\InboxProblem;
use App\Models\InboxNote;
use App\Models\InboxThread;
use App\Models\User;

/**
 * Write an internal note on a conversation. A note is for the team only:
 * nothing here ever calls a platform.
 *
 * The caller has checked that the member may write notes (inbox:note).
 */
class AddThreadNote
{
    public const MAX_LENGTH = 5000;

    /**
     * @throws InboxProblem
     */
    public function handle(InboxThread $thread, User $by, string $text): InboxNote
    {
        $text = trim($text);

        if ($text === '') {
            throw new InboxProblem('validation_failed', 'Write a note first.');
        }

        if (mb_strlen($text) > self::MAX_LENGTH) {
            throw new InboxProblem('validation_failed', 'A note can be '.self::MAX_LENGTH.' characters at most.');
        }

        $note = InboxNote::query()->create([
            'team_id' => $thread->team_id,
            'thread_id' => $thread->id,
            'author_id' => $by->id,
            'body' => $text,
        ]);

        // So lists that sync by `updated_at` notice the conversation changed.
        $thread->touch();

        return $note->setRelation('author', $by);
    }
}
