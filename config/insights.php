<?php

/*
|--------------------------------------------------------------------------
| Insights
|--------------------------------------------------------------------------
|
| How the daily sync of channel and post metrics behaves. Read through
| App\Insights\InsightsPolicy. See docs/ARCHITECTURE.md section 7.2.
|
*/

return [

    // The queue sync jobs go on.
    'queue' => env('INSIGHTS_QUEUE', 'default'),

    // A channel is synced again once its last sync is this old (hours).
    'sync_every_hours' => 20,

    // A failed sync is not tried again before this many minutes.
    'retry_after_minutes' => 55,

    // "Refresh now" for one channel, at most once in this many seconds.
    'refresh_cooldown' => 900,

    // How far back the first sync of a channel reads, where the platform
    // keeps history at all (days).
    'backfill_days' => 90,

    // When the platform says "slow down" without saying for how long (seconds).
    'rate_limit_default_wait' => 900,

    // The longest range one report may cover (days).
    'max_range_days' => 366,

    // Most published posts read for one report.
    'max_report_posts' => 2000,

    // How far back a workspace sees when its plan has Insights but nobody
    // set `insights.history_days` for it (days, today included).
    'min_history_days' => 30,

    // `insights:prune` deletes daily rows older than the longest history
    // any plan or workspace override allows, plus this many days.
    'prune_margin_days' => 30,

    // Rows deleted in one statement by `insights:prune`.
    'prune_chunk' => 5000,

    // Every post of a channel, back to the first one, made through Zenister
    // or not (App\Actions\Insights\SyncChannelPosts, `insights:posts`).
    'history' => [
        // Seconds one job may spend calling the platform before it stops and
        // leaves the rest for the next run (below the job's 80 s timeout).
        'budget_seconds' => 50,
        // Posts younger than this are "hot": their numbers still move.
        'hot_days' => 30,
        // A hot post's numbers are read again once they are this old (minutes).
        'hot_every_minutes' => 60,
        // An older post's numbers are read again once they are this old (days).
        'cold_every_days' => 7,
        // How often the newest page is read for posts made since (minutes).
        'check_every_minutes' => 60,
        // Most pages read when looking for new posts.
        'check_pages' => 3,
        // Most posts one analysis reads.
        'max_posts' => 20000,
    ],

    // Best time to post: built from the workspace's own published posts.
    'best_time' => [
        // Posts of this many days back are read (never further than the plan's history).
        'lookback_days' => 90,
        // A post's numbers are still moving in its first hours: younger posts are left out.
        'settle_hours' => 48,
        // Fewer posts with an engagement number than this: no heatmap, only "not enough posts yet".
        'min_posts' => 10,
        // A weekday and hour needs this many posts before it can be called a best time.
        'min_cell_posts' => 2,
        // Most "best times" named.
        'top' => 5,
        // Most posts read.
        'max_posts' => 5000,
    ],

];
