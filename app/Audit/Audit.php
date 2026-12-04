<?php

namespace App\Audit;

use App\Models\AuditLog;
use App\Models\Team;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;

/**
 * Writes the audit log (`audit_logs`): who did what, to what, from where.
 *
 *     Audit::record('workspace.member.removed', $member, ['role' => 'editor'], team: $team);
 *     Audit::admin('admin.user.suspended', $user, ['reason' => $reason], by: $admin);
 *     Audit::system('admin.user.superadmin_granted', $user);
 *
 * An entry made during a public API request, an MCP request or a flow's
 * step is attributed to that key, connected app or flow (`actor_type`
 * `api_key`, `mcp_client`, `flow`, with `via_id` and `via_name` naming it);
 * `actor_id` stays the member it acts as. Nothing has to be passed for
 * that: App\Audit\AuditVia knows what the running code acts through.
 *
 * Call it next to the write it describes, inside the same transaction when
 * there is one. Pass field names in `$changes`, never secret values: anything
 * under a key that looks like a secret is replaced before it is stored.
 */
final class Audit
{
    public const REDACTED = '[redacted]';

    /** Keys whose values are never stored, at any depth. */
    private const SECRET_KEY = '/password|passwd|secret|token|authorization|api[_-]?key|private[_-]?key|credential[_-]?value/i';

    /**
     * Record something a signed-in person did in the product, by hand or
     * through their API key, connected app or flow. With nobody signed in
     * (and no `$actor`), the entry is attributed to the system.
     *
     * @param  Model|array{0: string, 1: string|int}|null  $subject  A model, or [type, id] for things without one.
     * @param  array<string, mixed>  $changes
     */
    public static function record(
        string $action,
        Model|array|null $subject = null,
        array $changes = [],
        ?Team $team = null,
        ?string $summary = null,
        ?User $actor = null,
    ): AuditLog {
        $via = AuditVia::current();
        $actor ??= $via->user ?? self::currentUser();

        return self::write($via->type ?? ($actor === null ? AuditActor::System : AuditActor::User), $actor, $action, $subject, $changes, $team, $summary, $via);
    }

    /**
     * Record something a superadmin did in /admin.
     *
     * @param  Model|array{0: string, 1: string|int}|null  $subject
     * @param  array<string, mixed>  $changes
     */
    public static function admin(
        string $action,
        Model|array|null $subject = null,
        array $changes = [],
        ?Team $team = null,
        ?string $summary = null,
        ?User $by = null,
    ): AuditLog {
        $by ??= self::currentUser();

        return self::write($by === null ? AuditActor::System : AuditActor::Admin, $by, $action, $subject, $changes, $team, $summary);
    }

    /**
     * Record something no person did: an artisan command, a job, a webhook.
     *
     * @param  Model|array{0: string, 1: string|int}|null  $subject
     * @param  array<string, mixed>  $changes
     */
    public static function system(
        string $action,
        Model|array|null $subject = null,
        array $changes = [],
        ?Team $team = null,
        ?string $summary = null,
    ): AuditLog {
        // Inside an API or MCP request, or a flow's step, it was that key, app or flow that set it off.
        $via = AuditVia::current();

        return self::write($via->type ?? AuditActor::System, $via?->user, $action, $subject, $changes, $team, $summary, $via);
    }

    /**
     * Replace the value of every key that looks like a secret.
     *
     * @param  array<array-key, mixed>  $changes
     * @return array<array-key, mixed>
     */
    public static function redact(array $changes): array
    {
        foreach ($changes as $key => $value) {
            if (is_string($key) && preg_match(self::SECRET_KEY, $key) === 1) {
                $changes[$key] = self::REDACTED;

                continue;
            }

            if (is_array($value)) {
                $changes[$key] = self::redact($value);
            }
        }

        return $changes;
    }

    /**
     * What differs between two snapshots of a record, in the shape entries
     * use for an update. Empty when nothing differs.
     *
     * @param  array<string, mixed>  $before
     * @param  array<string, mixed>  $after
     * @return array{}|array{fields_changed: list<string>, before: array<string, mixed>, after: array<string, mixed>}
     */
    public static function diff(array $before, array $after): array
    {
        $changed = [];

        foreach (array_unique([...array_keys($before), ...array_keys($after)]) as $key) {
            if (($before[$key] ?? null) != ($after[$key] ?? null)) {
                $changed[] = $key;
            }
        }

        if ($changed === []) {
            return [];
        }

        return [
            'fields_changed' => $changed,
            'before' => array_intersect_key($before, array_flip($changed)),
            'after' => array_intersect_key($after, array_flip($changed)),
        ];
    }

    /**
     * The name an entry uses for a kind of record ("workspace" for a Team).
     */
    public static function subjectType(Model $subject): string
    {
        return $subject instanceof Team ? 'workspace' : Str::snake(class_basename($subject));
    }

    /**
     * @param  Model|array{0: string, 1: string|int}|null  $subject
     * @param  array<string, mixed>  $changes
     */
    private static function write(
        AuditActor $actorType,
        ?User $actor,
        string $action,
        Model|array|null $subject,
        array $changes,
        ?Team $team,
        ?string $summary,
        ?AuditVia $via = null,
    ): AuditLog {
        [$subjectType, $subjectId] = match (true) {
            $subject instanceof Model => [self::subjectType($subject), (string) $subject->getKey()],
            is_array($subject) => [$subject[0], (string) $subject[1]],
            default => [null, null],
        };

        return AuditLog::query()->create([
            'team_id' => $team?->id,
            'actor_type' => $actorType,
            'actor_id' => $actor?->id,
            'via_id' => $via?->id,
            'via_name' => $via?->name === null ? null : Str::limit($via->name, 255, ''),
            'action' => $action,
            'subject_type' => $subjectType,
            'subject_id' => $subjectId,
            'summary' => $summary === null ? null : Str::limit($summary, 500, ''),
            'changes' => $changes === [] ? null : self::redact($changes),
            ...self::requestContext(),
        ]);
    }

    private static function currentUser(): ?User
    {
        $user = auth()->user();

        return $user instanceof User ? $user : null;
    }

    /**
     * Where the request came from. Empty outside a web request.
     *
     * @return array{ip?: string|null, user_agent?: string|null, request_id?: string|null}
     */
    private static function requestContext(): array
    {
        if (app()->runningInConsole() && ! app()->runningUnitTests()) {
            return [];
        }

        $request = request();
        $userAgent = $request->userAgent();
        $requestId = $request->header('X-Request-Id');

        return [
            'ip' => $request->ip(),
            'user_agent' => $userAgent === null ? null : Str::limit($userAgent, 500, ''),
            'request_id' => is_string($requestId) && $requestId !== '' ? Str::limit($requestId, 100, '') : null,
        ];
    }
}
