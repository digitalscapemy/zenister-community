<?php

namespace App\Notifications\Concerns;

use App\Notifications\NotificationKind;
use App\Notifications\Preferences;

/**
 * What every Zenister notification has in common: the channels it goes out
 * on are narrowed to what the person asked for, and its database payload
 * always starts with the same five keys, which is all the notification
 * panel reads:
 *
 *   kind     NotificationKind value
 *   title    one plain sentence
 *   body     a second line, or null
 *   url      where it leads (absolute, as `route()` makes it), or null
 *   team_id  the workspace it belongs to, or null
 */
trait DescribesItself
{
    /**
     * @param  list<string>  $channels  `database`, `mail`
     * @return list<string>
     */
    protected function channelsFor(object $notifiable, NotificationKind $kind, array $channels): array
    {
        return app(Preferences::class)->filter($notifiable, $kind, $channels);
    }

    /**
     * @param  array<string, mixed>  $extra  Anything else worth keeping with the row.
     * @return array<string, mixed>
     */
    protected function payload(NotificationKind $kind, string $title, ?string $body, ?string $url, ?int $teamId, array $extra = []): array
    {
        return [
            'kind' => $kind->value,
            'title' => $title,
            'body' => $body === null || trim($body) === '' ? null : $body,
            'url' => $url,
            'team_id' => $teamId,
        ] + $extra;
    }
}
