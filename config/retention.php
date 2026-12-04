<?php

/*
|--------------------------------------------------------------------------
| How long data is kept (PDPA: retention limitation)
|--------------------------------------------------------------------------
|
| Days after which `php artisan retention:prune` (daily, routes/console.php)
| deletes rows. An empty value (`RETENTION_..._DAYS=`) or 0 keeps that kind
| of data for ever. docs/DATA-MODEL.md section 5 lists every table and
| which command enforces it; flow runs (90 days, `flows:run`), webhook
| deliveries (`webhooks.retention_days`, `webhooks:work`), insights
| (`insights:prune`) and media (`media:prune`) have their own.
|
*/

$days = function (string $key, ?int $default): ?int {
    $value = env($key, $default);

    return $value === null || $value === '' || (int) $value <= 0 ? null : (int) $value;
};

return [

    // Conversations in the Inbox (comments, messages, reviews, mentions written by
    // people outside the workspace) with no message for this long, with their notes.
    'inbox_days' => $days('RETENTION_INBOX_DAYS', 365),

    // Audit entries.
    'audit_days' => $days('RETENTION_AUDIT_DAYS', 730),

    // The history of publish attempts. The posts themselves and their results stay.
    'publish_attempts_days' => $days('RETENTION_PUBLISH_ATTEMPTS_DAYS', 180),

    // Batches that were scheduled completely, with their rows, counted from completion.
    'batches_days' => $days('RETENTION_BATCHES_DAYS', 90),

    // In-app notifications: read ones, and any at all.
    'notifications_read_days' => $days('RETENTION_NOTIFICATIONS_READ_DAYS', 90),
    'notifications_days' => $days('RETENTION_NOTIFICATIONS_DAYS', 365),

    // Media upload links, counted from the moment they expired or were used up.
    'upload_links_days' => $days('RETENTION_UPLOAD_LINKS_DAYS', 7),

    'exports' => [
        // How long a data export can be downloaded; then its file is removed.
        'download_days' => $days('RETENTION_EXPORT_DOWNLOAD_DAYS', 7) ?? 7,
        // How long the request itself (without the file) is remembered after that.
        'record_days' => $days('RETENTION_EXPORT_RECORD_DAYS', 30),
        // A person can ask for a new export this many hours after the last one.
        'request_every_hours' => (int) env('DATA_EXPORT_EVERY_HOURS', 24),
        // The private disk archives are written to.
        'disk' => env('DATA_EXPORT_DISK', 'local'),
    ],

];
