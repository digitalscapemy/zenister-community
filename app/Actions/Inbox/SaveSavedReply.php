<?php

namespace App\Actions\Inbox;

use App\Audit\Audit;
use App\Inbox\InboxProblem;
use App\Models\SavedReply;
use App\Models\Team;
use App\Models\User;

/**
 * Create or change one of the workspace's saved replies. Titles are unique
 * in a workspace: they are what people search by.
 *
 * The caller has checked that the member may manage them (saved-reply:manage).
 */
class SaveSavedReply
{
    public const MAX_TITLE = 80;

    public const MAX_BODY = 5000;

    /**
     * @throws InboxProblem
     */
    public function handle(Team $team, User $by, string $title, string $body, ?SavedReply $reply = null): SavedReply
    {
        $title = trim($title);
        $body = trim($body);

        if ($title === '' || $body === '') {
            throw new InboxProblem('validation_failed', 'A saved reply needs a title and a text.');
        }

        if (mb_strlen($title) > self::MAX_TITLE || mb_strlen($body) > self::MAX_BODY) {
            throw new InboxProblem('validation_failed', 'That is too long: '.self::MAX_TITLE.' characters for the title, '.self::MAX_BODY.' for the text.');
        }

        $taken = SavedReply::query()
            ->where('team_id', $team->id)
            ->whereRaw('LOWER(title) = ?', [mb_strtolower($title)])
            ->when($reply !== null, fn ($query) => $query->whereKeyNot($reply?->id))
            ->exists();

        if ($taken) {
            throw new InboxProblem('already_exists', 'There is already a saved reply with this title.', 409);
        }

        $created = $reply === null;
        $reply ??= new SavedReply(['team_id' => $team->id, 'created_by' => $by->id]);
        $reply->fill(['title' => $title, 'body' => $body])->save();

        Audit::record($created ? 'inbox.saved_reply.created' : 'inbox.saved_reply.updated', $reply, ['title' => $title], $team, $title, $by);

        return $reply;
    }

    public function delete(SavedReply $reply, User $by): void
    {
        Audit::record('inbox.saved_reply.deleted', $reply, ['title' => $reply->title], $reply->team, $reply->title, $by);

        $reply->delete();
    }
}
