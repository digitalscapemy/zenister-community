<?php

namespace App\Privacy;

use App\Audit\Audit;
use App\Enums\TeamRole;
use App\Models\Membership;
use App\Models\Team;
use App\Models\User;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use RuntimeException;
use ZipArchive;

/**
 * Writes a person's data as a zip of JSON files (PDPA: right of access).
 *
 *   account/…            what Zenister holds about the person
 *   workspaces/{slug}/…  the content of each workspace they own
 *
 * Every table is read with an explicit list of columns, so nothing secret
 * (password, two-factor secret, passkey credential, channel tokens, webhook
 * and flow signing secrets, API key hashes) can end up in the archive by
 * being added to a model later. Flow settings are passed through the audit
 * log's redaction as well.
 *
 * Other people's data is left out: of the Inbox only what the workspace's
 * own members wrote (replies, notes, saved replies), and of other members
 * only name, email and role, in workspaces the person owns.
 */
class DataExportBuilder
{
    /**
     * Write the archive to `$zipPath`.
     *
     * @return int The number of files in it.
     */
    public function build(User $user, string $zipPath): int
    {
        $zip = new ZipArchive;

        if ($zip->open($zipPath, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
            throw new RuntimeException('The export archive could not be created.');
        }

        $temporary = [];
        $files = 0;

        $add = function (string $name, iterable $rows) use ($zip, &$temporary, &$files): void {
            $path = (string) tempnam(sys_get_temp_dir(), 'zen-export-');
            $temporary[] = $path;
            $handle = fopen($path, 'w');

            if ($handle === false) {
                throw new RuntimeException('The export could not be written.');
            }

            fwrite($handle, '[');
            $first = true;

            foreach ($rows as $row) {
                fwrite($handle, ($first ? "\n" : ",\n").json_encode($row, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PARTIAL_OUTPUT_ON_ERROR));
                $first = false;
            }

            fwrite($handle, "\n]\n");
            fclose($handle);

            $zip->addFile($path, $name);
            $files++;
        };

        try {
            $zip->addFromString('README.txt', $this->readme($user));
            $files++;

            $this->account($user, $add);

            $owned = Team::query()
                ->whereIn('id', Membership::query()->where('user_id', $user->id)->where('role', TeamRole::Owner->value)->select('team_id'))
                ->orderBy('id')
                ->get();

            foreach ($owned as $team) {
                $this->workspace($team, 'workspaces/'.$team->slug.'/', $add);
            }

            $zip->close();
        } finally {
            foreach ($temporary as $path) {
                @unlink($path);
            }
        }

        return $files;
    }

    /**
     * @param  callable(string, iterable<mixed>): void  $add
     */
    private function account(User $user, callable $add): void
    {
        $add('account/profile.json', [[
            'id' => $user->id,
            'name' => $user->name,
            'email' => $user->email,
            'email_verified_at' => $user->email_verified_at?->toIso8601String(),
            'has_password' => $user->hasPassword(),
            'two_factor_enabled' => $user->two_factor_confirmed_at !== null,
            'status' => $user->status->value,
            'created_at' => $user->created_at?->toIso8601String(),
            'updated_at' => $user->updated_at?->toIso8601String(),
        ]]);

        $add('account/workspaces.json', $this->rows(
            DB::table('team_members')
                ->join('teams', 'teams.id', '=', 'team_members.team_id')
                ->whereNull('teams.deleted_at')
                ->where('team_members.user_id', $user->id)
                ->orderBy('team_members.id')
                ->select(['teams.name', 'teams.slug', 'team_members.role', 'team_members.created_at as joined_at']),
        ));

        $add('account/sign_in_identities.json', $this->table('social_identities', ['provider', 'provider_user_id', 'email', 'avatar_url', 'created_at'], ['user_id' => $user->id]));
        $add('account/passkeys.json', $this->table('passkeys', ['name', 'last_used_at', 'created_at'], ['user_id' => $user->id]));
        $add('account/onboarding.json', $this->table('user_onboardings', ['step', 'finished_at', 'welcomed_at', 'created_at'], ['user_id' => $user->id]));

        if (Schema::hasTable('sessions')) {
            $add('account/sessions.json', $this->table('sessions', ['ip_address', 'user_agent', 'last_activity'], ['user_id' => $user->id], 'last_activity'));
        }

        // The privacy notice and terms the person agreed to, when that record exists.
        if (Schema::hasTable('user_consents')) {
            $add('account/consents.json', $this->rows(DB::table('user_consents')->where('user_id', $user->id)));
        }

        $add('account/notifications.json', $this->rows(
            DB::table('notifications')
                ->where('notifiable_type', $user->getMorphClass())
                ->where('notifiable_id', $user->id)
                ->orderBy('created_at')
                ->select(['type', 'data', 'read_at', 'created_at']),
            fn (array $row) => [...$row, 'data' => json_decode((string) $row['data'], true)],
        ));

        $add('account/activity_log.json', $this->rows(
            DB::table('audit_logs')
                ->where('actor_id', $user->id)
                ->orderBy('created_at')
                ->select(['action', 'subject_type', 'subject_id', 'summary', 'changes', 'ip', 'user_agent', 'created_at']),
            fn (array $row) => [...$row, 'changes' => $row['changes'] === null ? null : json_decode((string) $row['changes'], true)],
        ));

        $add('account/connected_apps.json', $this->rows(
            DB::table('oauth_access_tokens')
                ->leftJoin('oauth_clients', 'oauth_clients.id', '=', 'oauth_access_tokens.client_id')
                ->where('oauth_access_tokens.user_id', $user->id)
                ->orderBy('oauth_access_tokens.created_at')
                ->select(['oauth_clients.name as app', 'oauth_access_tokens.scopes', 'oauth_access_tokens.revoked', 'oauth_access_tokens.created_at', 'oauth_access_tokens.expires_at']),
        ));
    }

    /**
     * @param  callable(string, iterable<mixed>): void  $add
     */
    private function workspace(Team $team, string $dir, callable $add): void
    {
        $own = ['team_id' => $team->id];
        $json = fn (string ...$columns) => function (array $row) use ($columns) {
            foreach ($columns as $column) {
                $decoded = $row[$column] === null ? null : json_decode((string) $row[$column], true);
                $row[$column] = is_array($decoded) ? Audit::redact($decoded) : $decoded;
            }

            return $row;
        };

        $add($dir.'workspace.json', [[
            'id' => $team->id,
            'name' => $team->name,
            'slug' => $team->slug,
            'timezone' => $team->timezone,
            'personal' => $team->is_personal,
            'created_at' => $team->created_at?->toIso8601String(),
        ]]);

        $add($dir.'members.json', $this->rows(
            DB::table('team_members')
                ->join('users', 'users.id', '=', 'team_members.user_id')
                ->where('team_members.team_id', $team->id)
                ->orderBy('team_members.id')
                ->select(['users.name', 'users.email', 'team_members.role', 'team_members.created_at as joined_at']),
        ));

        $add($dir.'invitations.json', $this->table('team_invitations', ['email', 'role', 'expires_at', 'accepted_at', 'created_at'], $own));
        $add($dir.'channels.json', $this->table('channels', ['id', 'platform', 'kind', 'name', 'handle', 'profile_url', 'status', 'last_published_at', 'disconnected_at', 'created_at'], $own));
        $add($dir.'posts.json', $this->table('posts', ['id', 'author_id', 'origin', 'status', 'body', 'options', 'schedule_mode', 'scheduled_at', 'timezone', 'published_at', 'created_at', 'updated_at', 'deleted_at'], $own, 'created_at', $json('options')));
        $add($dir.'post_targets.json', $this->table('post_targets', ['id', 'post_id', 'channel_id', 'platform', 'post_type', 'status', 'body_override', 'options', 'scheduled_at', 'published_at', 'external_id', 'external_url', 'error_code', 'error_message', 'created_at'], $own, 'created_at', $json('options')));
        $add($dir.'media.json', $this->table('media', ['id', 'uploaded_by', 'origin', 'kind', 'status', 'original_name', 'mime', 'size_bytes', 'width', 'height', 'duration_ms', 'alt_text', 'created_at', 'deleted_at'], $own));
        $add($dir.'series.json', $this->table('post_series', ['id', 'template', 'frequency', 'interval', 'weekdays', 'month_day', 'local_time', 'timezone', 'starts_on', 'ends_on', 'status', 'created_at'], $own, 'created_at', $json('template', 'weekdays')));
        $add($dir.'queue_slots.json', $this->table('queue_slots', ['channel_id', 'weekday', 'local_time', 'active'], $own, 'channel_id'));
        $add($dir.'batches.json', $this->table('batch_imports', ['id', 'name', 'source', 'timezone', 'status', 'total_rows', 'scheduled_rows', 'failed_rows', 'completed_at', 'created_at'], $own));
        $add($dir.'flows.json', $this->table('flows', ['id', 'name', 'recipe_key', 'status', 'trigger_type', 'trigger_config', 'conditions', 'actions', 'run_count', 'last_run_at', 'created_at', 'deleted_at'], $own, 'created_at', $json('trigger_config', 'conditions', 'actions')));
        $add($dir.'feeds.json', $this->table('sources', ['id', 'kind', 'url', 'title', 'site_url', 'status', 'created_at'], $own));
        $add($dir.'webhooks.json', $this->table('webhook_endpoints', ['id', 'url', 'description', 'events', 'channel_ids', 'status', 'created_at'], $own, 'created_at', $json('events', 'channel_ids')));
        $add($dir.'api_keys.json', $this->table('api_keys', ['id', 'name', 'livemode', 'token_prefix', 'token_last_four', 'scopes', 'expires_at', 'last_used_at', 'revoked_at', 'created_at'], $own, 'created_at', $json('scopes')));
        $add($dir.'saved_replies.json', $this->table('saved_replies', ['id', 'title', 'body', 'usage_count', 'created_at'], $own));
        $add($dir.'inbox_notes.json', $this->table('inbox_notes', ['id', 'thread_id', 'author_id', 'body', 'created_at'], $own));

        // Only what the workspace's members sent. What other people wrote to the channels is their data.
        $add($dir.'inbox_replies.json', $this->rows(
            DB::table('inbox_messages')
                ->where('team_id', $team->id)
                ->where('direction', 'out')
                ->whereNotNull('sent_via')
                ->orderBy('sent_at')
                ->select(['id', 'thread_id', 'channel_id', 'body', 'delivery_status', 'sent_by', 'sent_via', 'sent_at']),
        ));

        $add($dir.'invoices.json', $this->rows(DB::table('invoices')->where('team_id', $team->id)->orderBy('created_at')->select($this->existing('invoices', ['number', 'status', 'currency', 'total_minor', 'issued_at', 'paid_at', 'created_at']))));
    }

    /**
     * Rows of one table: only the listed columns that exist, oldest first.
     *
     * @param  list<string>  $columns
     * @param  array<string, int|string>  $where
     * @param  (callable(array<string, mixed>): array<string, mixed>)|null  $map
     * @return iterable<array<string, mixed>>
     */
    private function table(string $table, array $columns, array $where, string $orderBy = 'created_at', ?callable $map = null): iterable
    {
        if (! Schema::hasTable($table)) {
            return [];
        }

        return $this->rows(DB::table($table)->where($where)->orderBy($orderBy)->select($this->existing($table, $columns)), $map);
    }

    /**
     * @param  list<string>  $columns
     * @return list<string>
     */
    private function existing(string $table, array $columns): array
    {
        return array_values(array_intersect($columns, Schema::getColumnListing($table)));
    }

    /**
     * @param  (callable(array<string, mixed>): array<string, mixed>)|null  $map
     * @return iterable<array<string, mixed>>
     */
    private function rows(Builder $query, ?callable $map = null): iterable
    {
        foreach ($query->cursor() as $row) {
            /** @var array<string, mixed> $values */
            $values = (array) $row;

            yield $map === null ? $values : $map($values);
        }
    }

    private function readme(User $user): string
    {
        $app = (string) config('app.name', 'Zenister');

        return implode("\n", [
            "{$app} data export",
            'Made for: '.$user->email,
            'Made at: '.now()->toIso8601String(),
            '',
            'account/     what '.$app.' holds about you: profile, sign-in methods, workspaces,',
            '             notifications, connected apps and the record of what you did.',
            'workspaces/  one folder for each workspace you own: channels, posts, media',
            '             (descriptions, not the files), flows, webhooks, API keys, team',
            '             members, and what your team wrote in the Inbox.',
            '',
            'Left out on purpose: passwords, sign-in secrets, platform tokens and signing',
            'secrets, and messages other people wrote to your channels.',
            '',
        ]);
    }
}
