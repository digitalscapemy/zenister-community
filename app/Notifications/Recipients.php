<?php

namespace App\Notifications;

use App\Enums\TeamRole;
use App\Models\User;
use Illuminate\Database\Eloquent\Collection;

/**
 * Who a workspace-wide notice goes to.
 */
final class Recipients
{
    /**
     * The owner and the admins of a workspace, and, when given, other
     * people who are still members of it (whoever connected a channel,
     * whoever scheduled a batch).
     *
     * @param  list<int|null>  $alsoMembers  User IDs; anyone who is not a member is left out.
     * @return Collection<int, User>
     */
    public static function managers(int $teamId, array $alsoMembers = []): Collection
    {
        $also = array_values(array_filter($alsoMembers, fn (?int $id) => $id !== null));

        return User::query()
            ->whereHas('teamMemberships', fn ($members) => $members
                ->where('team_id', $teamId)
                ->where(fn ($who) => $who
                    ->whereIn('role', [TeamRole::Owner->value, TeamRole::Admin->value])
                    ->when($also !== [], fn ($query) => $query->orWhereIn('user_id', $also))))
            ->get();
    }

    /**
     * One person, if they are still a member of the workspace.
     */
    public static function member(int $teamId, ?int $userId): ?User
    {
        if ($userId === null) {
            return null;
        }

        return User::query()
            ->whereKey($userId)
            ->whereHas('teamMemberships', fn ($members) => $members->where('team_id', $teamId))
            ->first();
    }
}
