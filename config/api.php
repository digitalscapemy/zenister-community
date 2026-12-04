<?php

/*
|--------------------------------------------------------------------------
| Public API (v1)
|--------------------------------------------------------------------------
|
| The numbers of docs/API.md section 1. Routes are in routes/api.php, the
| code in app/Api and app/Http/Controllers/Api/V1.
|
*/

return [

    // Most keys one workspace may have that are not revoked.
    'max_keys' => 50,

    // Requests per minute, per workspace, shared by all of its keys
    // (docs/API.md section 1.9), by how many channels it has connected.
    // /mcp uses them too.
    'rate_tiers' => [
        ['from_channels' => 0, 'per_minute' => 60],
        ['from_channels' => 3, 'per_minute' => 600],
        ['from_channels' => 2001, 'per_minute' => 1200],
    ],

    // A number here replaces the tier for every workspace (null = use the
    // tiers). Without one, `heavy` is a per-second window of
    // max(6, tier / 60).
    'rate_limits' => [
        'standard' => is_numeric(env('API_RATE_LIMIT_STANDARD')) ? (int) env('API_RATE_LIMIT_STANDARD') : null,
        'heavy' => is_numeric(env('API_RATE_LIMIT_HEAVY')) ? (int) env('API_RATE_LIMIT_HEAVY') : null,
        // `POST /batches` only: a batch can hold thousands of rows.
        'batch_create' => (int) env('API_RATE_LIMIT_BATCH_CREATE', 10),
    ],

    // Largest request body, in bytes.
    'max_body_bytes' => 1024 * 1024,

    // How long an `Idempotency-Key` is remembered, in hours, and how long a
    // request that never finished blocks a retry, in seconds.
    'idempotency' => [
        'ttl_hours' => 24,
        'lock_seconds' => 60,
    ],

    // How long a `next_cursor` can be sent back, in hours.
    'cursor_ttl_hours' => 24,

    // A key's `last_used_at` is written at most this often, in seconds.
    'last_used_interval' => 60,

    // Connect links (`POST /connect_links`): how long the signed address
    // works, in minutes.
    'connect_links' => [
        'default_minutes' => 30,
        'min_minutes' => 5,
        'max_minutes' => 1440,
    ],

    // Hosted media upload links (`POST /media/upload_links`): how many files
    // one link takes, how long it works, and the most bytes it takes in
    // all. Each file's own cap is in config/media.php, and the workspace's
    // storage is the plan's.
    'upload_links' => [
        'default_files' => 10,
        'max_files' => 20,
        'default_minutes' => 30,
        'min_minutes' => 5,
        'max_minutes' => 120,
        'max_total_bytes' => (int) env('API_UPLOAD_LINK_MAX_BYTES', 2 * 1024 ** 3),
    ],

];
