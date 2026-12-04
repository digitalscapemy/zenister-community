<?php

/*
|--------------------------------------------------------------------------
| Outbound webhooks
|--------------------------------------------------------------------------
|
| How events are delivered to customers' endpoints. The contract is
| docs/API.md section 5; these are its numbers. Read through
| App\Webhooks\DeliveryPolicy.
|
*/

return [

    // The queue delivery jobs go on. The default queue, so every worker
    // picks them up as it is. To give deliveries their own workers, name a
    // queue here (WEBHOOK_QUEUE=deliver) and start workers with --queue=deliver.
    'queue' => env('WEBHOOK_QUEUE', 'default'),

    // Most endpoints one workspace may have.
    'max_endpoints' => 20,

    // An endpoint has this long to answer with a 2xx.
    'timeout' => 10,
    'connect_timeout' => 5,

    // Attempts per event, and the wait after attempt 1, 2, ... 7 fails.
    'max_attempts' => 8,
    'backoff' => [30, 120, 600, 3600, 14400, 43200, 86400],

    // Each wait is made longer by up to this share, so retries do not line up.
    'jitter' => 0.1,

    // A `Retry-After` on a 429 or 503 is followed when it is longer than
    // the schedule, up to this many seconds.
    'retry_after_max' => 3600,

    // An endpoint is switched off when nothing was delivered for this many
    // days AND this many events ran out of attempts in that time. The
    // owners are warned after `warn_after_days`.
    'disable_after_days' => 5,
    'disable_after_exhausted' => 10,
    'warn_after_days' => 2,

    // How long a worker may hold one delivery before another may take it.
    'lease_seconds' => 60,

    // Deliveries are kept, and can be sent again, for this many days.
    'retention_days' => 30,

    // How much of an endpoint's answer is kept in the log.
    'response_excerpt_bytes' => 1024,

];
