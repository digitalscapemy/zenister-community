<?php

namespace App\Actions\Account;

use App\Actions\Teams\DeleteTeam;
use App\Audit\Audit;
use App\Enums\TeamRole;
use App\Models\ApiKey;
use App\Models\DataExport;
use App\Models\Membership;
use App\Models\Team;
use App\Models\User;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Laravel\Passport\Passport;

/**
 * Delete a person's account and their personal data (PDPA).
 *
 * Workspaces:
 *  - one they own alone is deleted with everything in it (DeleteTeam);
 *  - one they own with other members blocks the deletion (blockers()):
 *    those people would lose a workspace nobody can manage;
 *  - one they only belong to loses the membership.
 *
 * What they made in workspaces that stay (posts, media, notes, replies,
 * flows, channels they connected) stays with the workspace; the database
 * sets the reference to the person to null (`on delete set null`), and a
 * flow they acted as is handed to the owner by `flows:run`.
 *
 * Removed: sessions, passkeys, two-factor secrets, sign-in identities,
 * connected apps (OAuth tokens), notifications, onboarding, password reset
 * tokens, invitations to their address and invitations they sent, data
 * exports. API keys they made are revoked, upload links they made expire.
 *
 * Audit entries are kept without the person: no actor ID, IP address or
 * browser, and their name and email replaced wherever an entry quotes them.
 * `email_suppressions` is kept: it is why we never write to that address again.
 */
class DeleteAccount
{
    public const PLACEHOLDER = '[deleted user]';

    public function __construct(private DeleteTeam $deleteTeam) {}

    /**
     * Workspaces that keep the account from being deleted: the person is
     * the only owner and other people are members.
     *
     * @return Collection<int, Team>
     */
    public function blockers(User $user): Collection
    {
        return $this->ownedTeams($user)
            ->filter(fn (Team $team) => ! $this->hasAnotherOwner($team, $user) && $this->hasOtherMembers($team, $user))
            ->values();
    }

    public function handle(User $user): void
    {
        DB::transaction(function () use ($user) {
            foreach ($this->ownedTeams($user) as $team) {
                if (! $this->hasOtherMembers($team, $user)) {
                    $this->deleteTeam->handle($team, $user);
                }
            }

            foreach (Membership::query()->where('user_id', $user->id)->get() as $membership) {
                $role = $membership->role;
                $team = Team::query()->find($membership->team_id);
                $membership->delete();

                if ($team !== null) {
                    Audit::system('workspace.member.left', ['user', $user->id], ['role' => $role->value, 'reason' => 'account_deleted'], $team);
                }
            }

            ApiKey::query()->where('created_by', $user->id)->whereNull('revoked_at')->update(['revoked_at' => now()]);

            DB::table('media_upload_links')
                ->where('created_by', $user->id)
                ->whereNull('completed_at')
                ->where('expires_at', '>', now())
                ->update(['expires_at' => now()]);

            $this->forgetConnectedApps($user);

            $user->notifications()->delete();

            if (Schema::hasTable('sessions')) {
                DB::table('sessions')->where('user_id', $user->id)->delete();
            }

            DB::table('password_reset_tokens')->where('email', $user->email)->delete();
            DB::table('team_invitations')->whereRaw('LOWER(email) = ?', [Str::lower($user->email)])->delete();

            foreach (DataExport::query()->where('user_id', $user->id)->get() as $export) {
                if ($export->path !== null) {
                    Storage::disk($export->disk)->delete($export->path);
                }

                $export->delete();
            }

            // Written before the log is anonymised, so this entry loses the request's IP address too.
            Audit::system('auth.account.deleted', ['user', $user->id]);

            $this->anonymiseAudit($user);

            // Passkeys, sign-in identities, onboarding, memberships and sent invitations go with the row.
            $user->delete();
        });
    }

    /**
     * @return Collection<int, Team>
     */
    private function ownedTeams(User $user): Collection
    {
        return Team::query()
            ->whereIn('id', Membership::query()->where('user_id', $user->id)->where('role', TeamRole::Owner->value)->select('team_id'))
            ->get();
    }

    private function hasOtherMembers(Team $team, User $user): bool
    {
        return $team->memberships()->where('user_id', '!=', $user->id)->exists();
    }

    private function hasAnotherOwner(Team $team, User $user): bool
    {
        return $team->memberships()->where('user_id', '!=', $user->id)->where('role', TeamRole::Owner->value)->exists();
    }

    private function forgetConnectedApps(User $user): void
    {
        $tokens = Passport::token()->newQuery()->where('user_id', $user->id);

        Passport::refreshToken()->newQuery()->whereIn('access_token_id', (clone $tokens)->select('id'))->delete();
        $tokens->delete();

        Passport::authCode()->newQuery()->where('user_id', $user->id)->delete();
        DB::table('oauth_device_codes')->where('user_id', $user->id)->delete();
    }

    /**
     * Take the person out of the audit log without losing what happened.
     * `audit_logs` is written through the query builder here: the model
     * refuses every change, and this is the one place an entry is edited.
     */
    private function anonymiseAudit(User $user): void
    {
        $email = [$user->email];
        // The name is only replaced in entries about or by the person: a short name is also an ordinary word.
        $emailAndName = array_values(array_filter([$user->email, $user->name], fn (?string $value) => is_string($value) && mb_strlen($value) >= 3));

        $subjectId = (string) $user->id;
        $own = fn ($query) => $query
            ->where('actor_id', $user->id)
            ->orWhere(fn ($about) => $about->where('subject_type', 'user')->where('subject_id', $subjectId));

        $pattern = '%'.str_replace(['!', '%', '_'], ['!!', '!%', '!_'], Str::lower($user->email)).'%';

        DB::table('audit_logs')
            ->where(fn ($query) => $own($query)
                ->orWhereRaw("LOWER(summary) LIKE ? ESCAPE '!'", [$pattern])
                ->orWhereRaw("LOWER(CAST(changes AS TEXT)) LIKE ? ESCAPE '!'", [$pattern]))
            ->select(['id', 'actor_id', 'subject_type', 'subject_id', 'summary', 'changes'])
            ->chunkById(500, function ($rows) use ($user, $subjectId, $email, $emailAndName) {
                foreach ($rows as $row) {
                    $isOwn = (int) $row->actor_id === $user->id || ($row->subject_type === 'user' && (string) $row->subject_id === $subjectId);
                    $needles = $isOwn ? $emailAndName : $email;

                    DB::table('audit_logs')->where('id', $row->id)->update([
                        'summary' => $row->summary === null ? null : self::scrub((string) $row->summary, $needles),
                        'changes' => $row->changes === null ? null : self::scrubJson((string) $row->changes, $needles),
                        ...($isOwn ? ['ip' => null, 'user_agent' => null] : []),
                        ...((int) $row->actor_id === $user->id ? ['actor_id' => null] : []),
                    ]);
                }
            });
    }

    /**
     * @param  list<string>  $needles
     */
    private static function scrub(string $text, array $needles): string
    {
        foreach ($needles as $needle) {
            $text = (string) preg_replace('/'.preg_quote($needle, '/').'/iu', self::PLACEHOLDER, $text);
        }

        return $text;
    }

    /**
     * @param  list<string>  $needles
     */
    private static function scrubJson(string $json, array $needles): string
    {
        $decoded = json_decode($json, true);

        if (! is_array($decoded)) {
            return $json;
        }

        array_walk_recursive($decoded, function (mixed &$value) use ($needles) {
            if (is_string($value)) {
                $value = self::scrub($value, $needles);
            }
        });

        return (string) json_encode($decoded);
    }
}
