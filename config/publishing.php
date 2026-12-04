<?php

/*
|--------------------------------------------------------------------------
| Publishing engine
|--------------------------------------------------------------------------
|
| How the engine claims, retries and gives up. See docs/ARCHITECTURE.md
| section 5. Read through App\Posts\PublishingPolicy.
|
*/

return [

    // The queue publish jobs go on. The default queue, so every worker picks
    // them up as it is. To give publishing its own workers, name a queue
    // here (PUBLISH_QUEUE=publish) and start workers with --queue=publish.
    'queue' => env('PUBLISH_QUEUE', 'default'),

    // Each platform's publish jobs on a queue of their own (`publish-facebook`,
    // `publish-threads`, ...), so a slow platform never holds up the others.
    // The worker listens on all of them by default (`php artisan
    // publishing:queues`); to give one platform its own workers, start a
    // worker with WORKER_QUEUES=publish-threads. Off: every publish job on
    // the queue above.
    'queue_per_platform' => (bool) env('PUBLISH_QUEUE_PER_PLATFORM', true),
    'platform_queue_prefix' => 'publish-',

    // How long a claim lasts. A worker extends it before every step; a
    // target whose lease ran out is claimed again and resumes.
    'lease_seconds' => 120,

    // Most targets claimed in one statement.
    'claim_batch' => 500,

    // Temporary failures (network, 5xx): wait this long before attempt 2,
    // 3, 4 and 5, then give up.
    'max_attempts' => 5,
    'backoff' => [60, 300, 900, 3600],

    // Each wait is moved by up to this share, so retries do not line up.
    'jitter' => 0.1,

    // Rate limits do not use the attempt budget. Wait what the platform
    // asks (or the default), but give up after the longest total wait.
    'rate_limit_default_wait' => 300,
    'rate_limit_max_wait' => 86400,

    // Zenister's own app was refused: look again after this long.
    'app_credentials_recheck' => 900,

    // Looking again at a step that answered "not ready yet" (a Threads or
    // Instagram container, a video being processed). The connector says how
    // often to look once the platform is slow; young waits are checked
    // sooner: at most `fast` seconds during the first `fast_for` seconds of
    // the wait, at most `medium` until `medium_for`. A wait of up to
    // `inline_max_delay` seconds is spent in the running job (no trip
    // through the queue) while the job is younger than `inline_budget`
    // seconds. A run starts no new step after `run_budget` seconds: it goes
    // on in a fresh job. Polling every 2 to 3 seconds in the job took a
    // six-part Threads text thread from 70 s to well under 20.
    'poll' => [
        'fast' => (int) env('PUBLISH_POLL_FAST', 2),
        'fast_for' => 20,
        'medium' => (int) env('PUBLISH_POLL_MEDIUM', 5),
        'medium_for' => 120,
        'inline_max_delay' => (int) env('PUBLISH_POLL_INLINE_MAX', 3),
        'inline_budget' => (int) env('PUBLISH_POLL_INLINE_BUDGET', 20),
        'run_budget' => (int) env('PUBLISH_RUN_BUDGET', 40),
    ],

    // A platform may process media this long before the target fails. This
    // is the fallback for every platform not listed under `processing_wait`.
    'max_processing_wait' => 1800,

    // The same, per platform, in seconds. Video takes longer on some. The
    // time a chunked upload takes counts too (it starts at the first wait).
    // TO BE VERIFIED: nothing here was measured against a real platform;
    // the numbers are cautious guesses from general knowledge.
    'processing_wait' => [
        'tiktok' => 21600,      // 6 h: moderation can sit between upload and publish
        'youtube' => 7200,      // 2 h: a large upload in slices, then processing
        'instagram' => 3600,    // 1 h: reel and video containers
        'facebook' => 3600,     // 1 h: page video
        'linkedin' => 3600,     // 1 h: video assets
        'pinterest' => 3600,    // 1 h: video pins
        'x' => 3600,            // 1 h: chunked video, then processing
    ],

    /*
    |--------------------------------------------------------------------------
    | One channel, one post at a time
    |--------------------------------------------------------------------------
    |
    | Only one worker at a time talks to a platform for a channel (a lease on
    | the channel row, App\Actions\Engine\ChannelPublishLock). A target that
    | finds the channel busy goes back to waiting, without using an attempt.
    |
    | `seconds`: how long the lease lasts when the worker dies. Keep it above
    | the publish job's timeout (80 s).
    | `retry_seconds`: the safety net for a waiting target. The worker that
    | finishes wakes the next one itself, so this is rarely what ends the wait.
    |
    */
    'channel_lock' => [
        'seconds' => 120,
        'retry_seconds' => 60,
    ],

    /*
    |--------------------------------------------------------------------------
    | Pacing: a gap between posts, and caps per hour and per day
    |--------------------------------------------------------------------------
    |
    | PUBLISH_PACING=false switches gaps and caps off (the test suite does).
    | The lock above stays.
    |
    | `min_gap`: seconds between two posts going out on one channel. A post
    | that comes too soon waits for the rest of the gap.
    |
    | `caps`: the most posts one channel publishes in any 60 minutes and in
    | any 24 hours (rolling, counted from what was published). Null = no cap.
    | A post over the cap is HELD and goes out by itself when there is room;
    | it is never failed.
    |
    | TO BE VERIFIED: every number below comes from general knowledge of the
    | platforms' public documentation, not from a call to a real platform.
    | Where a platform's limit depends on the app's tier, or is counted for
    | the whole app and not per account, the cap is left open (null) and the
    | platform's own "slow down" answer is what paces us (rate_limit_*).
    |
    */
    'pacing' => (bool) env('PUBLISH_PACING', true),

    'min_gap' => [
        'default' => 10,
        'platforms' => [
            'instagram' => 20,
            'tiktok' => 30,
            'bluesky' => 2,
            'mastodon' => 2,
            'telegram' => 3,        // bots: about one message a second per chat
            'tumblr' => 5,
            'wordpress' => 0,       // the workspace's own site
        ],
    ],

    'caps' => [
        'default' => ['hour' => null, 'day' => null],
        'platforms' => [
            'instagram' => ['hour' => null, 'day' => 50],       // documented: API-published posts per 24 h (25, later raised)
            'threads' => ['hour' => null, 'day' => 250],        // documented: 250 API-published posts per 24 h
            'tiktok' => ['hour' => null, 'day' => 15],          // Direct Post: about 15 a day per creator
            'linkedin' => ['hour' => null, 'day' => 100],       // member posts: about 150 a day
            'tumblr' => ['hour' => null, 'day' => 250],         // 250 posts a day per blog
            'bluesky' => ['hour' => 1600, 'day' => 11600],      // 5,000 / 35,000 points; a post costs 3
            'x' => ['hour' => null, 'day' => null],             // depends on the app's tier (17 a day on Free, 100 on Basic)
            'youtube' => ['hour' => null, 'day' => null],       // upload quota is counted for the whole app, not per channel
            'telegram' => ['hour' => null, 'day' => null],      // paced by the gap
        ],
    ],

    // A platform dropped an upload session (or a prepared container) that an
    // earlier step had opened: the plan starts over from that step, at most
    // this many times in a row, after this many seconds. Then the target fails.
    'max_plan_restarts' => 2,
    'plan_restart_delay' => 5,

    // An error of our own is tried this many times.
    'internal_max_attempts' => 2,

    // Large files (YouTube, TikTok video) go to the platform in chunks. One
    // run of the upload step sends for `slice_seconds`, then lets go of the
    // worker; the next run goes on where the platform says it stopped. Keep
    // slice + chunk_timeout below `lease_seconds` and the worker's --timeout.
    // `chunk_bytes` overrides every platform's own chunk size (tests, tuning).
    'upload' => [
        'slice_seconds' => 25,
        'chunk_timeout' => 60,
        'chunk_bytes' => null,
    ],

];
