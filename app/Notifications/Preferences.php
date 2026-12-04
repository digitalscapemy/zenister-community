<?php

namespace App\Notifications;

use App\Models\User;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * What each person wants to be told, and how: per kind, in the app and by
 * email (Settings, Notifications). Stored in `notification_preferences`,
 * one row per person and kind they changed; a kind without a row follows
 * `NotificationKind::defaults()`.
 *
 * Email that is billing-critical or about the account cannot be switched
 * off (`NotificationKind::emailLocked()`).
 */
class Preferences
{
    private const TABLE = 'notification_preferences';

    /**
     * Every kind with what applies for this person.
     *
     * @return array<string, array{in_app: bool, email: bool}>
     */
    public function for(User $user): array
    {
        $stored = DB::table(self::TABLE)->where('user_id', $user->id)->get()->keyBy('kind');

        $all = [];

        foreach (NotificationKind::cases() as $kind) {
            $row = $stored->get($kind->value);

            $all[$kind->value] = $this->resolve($kind, $row === null ? null : (bool) $row->in_app, $row === null ? null : (bool) $row->email);
        }

        return $all;
    }

    /**
     * Save a person's choices. Kinds that are left out keep what they had;
     * a channel a kind does not have, or may not switch off, is ignored.
     *
     * @param  array<string, array{in_app?: bool, email?: bool}>  $choices  Keyed by kind.
     */
    public function save(User $user, array $choices): void
    {
        $current = $this->for($user);
        $rows = [];

        foreach ($choices as $key => $choice) {
            $kind = NotificationKind::tryFrom((string) $key);

            if ($kind === null) {
                continue;
            }

            $resolved = $this->resolve(
                $kind,
                (bool) ($choice['in_app'] ?? $current[$kind->value]['in_app']),
                (bool) ($choice['email'] ?? $current[$kind->value]['email']),
            );

            $rows[] = [
                'user_id' => $user->id,
                'kind' => $kind->value,
                'in_app' => $resolved['in_app'],
                'email' => $resolved['email'],
                'created_at' => now(),
                'updated_at' => now(),
            ];
        }

        if ($rows !== []) {
            DB::table(self::TABLE)->upsert($rows, ['user_id', 'kind'], ['in_app', 'email', 'updated_at']);
        }
    }

    /**
     * The channels (`database`, `mail`) of a notification that this person
     * wants. Anyone who is not a user (an email address that was invited)
     * gets everything.
     *
     * @param  list<string>  $channels
     * @return list<string>
     */
    public function filter(object $notifiable, NotificationKind $kind, array $channels): array
    {
        if (! $notifiable instanceof User) {
            return $channels;
        }

        try {
            $row = DB::table(self::TABLE)->where('user_id', $notifiable->id)->where('kind', $kind->value)->first();
        } catch (Throwable $e) {
            // Preferences that cannot be read must not stop the notice itself.
            report($e);

            $row = null;
        }

        $wants = $this->resolve($kind, $row === null ? null : (bool) $row->in_app, $row === null ? null : (bool) $row->email);

        return array_values(array_filter($channels, fn (string $channel) => match ($channel) {
            'database' => $wants['in_app'],
            'mail' => $wants['email'],
            default => true,
        }));
    }

    /**
     * @return array{in_app: bool, email: bool}
     */
    private function resolve(NotificationKind $kind, ?bool $inApp, ?bool $email): array
    {
        $defaults = $kind->defaults();

        return [
            'in_app' => $kind->inApp() && ($inApp ?? $defaults['in_app']),
            'email' => $kind->byEmail() && ($kind->emailLocked() || ($email ?? $defaults['email'])),
        ];
    }
}
