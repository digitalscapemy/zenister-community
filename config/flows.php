<?php

/*
|--------------------------------------------------------------------------
| Flows
|--------------------------------------------------------------------------
|
| The safety rails of automation (docs/ARCHITECTURE.md section 7.3) and how
| RSS/Atom sources are polled. None of these can be switched off from the
| product; they are here so an operator can tune them.
|
*/

return [

    // Runs of one flow that may start within an hour. Beyond that, feed items
    // wait their turn and other triggers are skipped.
    'max_runs_per_hour' => (int) env('FLOWS_MAX_RUNS_PER_HOUR', 60),

    // Runs that fail in a row before a flow pauses itself and tells its owner.
    'pause_after_failures' => (int) env('FLOWS_PAUSE_AFTER_FAILURES', 10),

    // How many flows deep a chain may go (a post made by a flow that sets off
    // another flow, and so on). A flow is never set off by its own work.
    'max_depth' => (int) env('FLOWS_MAX_DEPTH', 3),

    // One automatic reply per person per flow within this many hours.
    'reply_cooldown_hours' => (int) env('FLOWS_REPLY_COOLDOWN_HOURS', 24),

    // Seconds a claimed run belongs to its worker before another may take it.
    'lease_seconds' => 300,

    // Runs the dispatcher picks up per pass.
    'dispatch_batch' => 100,

    // Most actions in one flow, and most conditions.
    'max_actions' => 10,
    'max_conditions' => 10,

    'sources' => [
        // Feeds one workspace may add.
        'max_per_team' => (int) env('FLOWS_MAX_SOURCES', 25),
        // How often a feed may be checked, in minutes. The first is the default.
        'intervals' => [15, 60, 360, 1440],
        // Most new items of one check that set flows off. The rest are only remembered.
        'max_items_per_poll' => 10,
        // Bytes of a feed that are read.
        'max_bytes' => 2 * 1024 * 1024,
        // Failed checks in a row before a feed is shown as failing.
        'failing_after' => 3,
        // Feeds checked per pass of the scheduler.
        'poll_batch' => 50,
    ],

];
