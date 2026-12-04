<?php

/*
|--------------------------------------------------------------------------
| Inbox
|--------------------------------------------------------------------------
|
| How the inbox pulls from platforms. See docs/ARCHITECTURE.md section 7.1.
| How often a platform is asked is the connector's own number
| (InboxManifest::$pollSeconds); these are the limits around it.
|
*/

return [

    // How far back the first pull of a channel goes, in days. 0: only what is
    // said from the moment the channel was connected.
    'backfill_days' => (int) env('INBOX_BACKFILL_DAYS', 0),

    // Every later pull looks this far before the last one, so an item a
    // platform listed late is not missed. Storing is idempotent.
    'overlap_minutes' => 360,

    // Most pages read in one pull when the connector says there is more.
    'max_pages' => 5,

    // Longest wait between two pulls of a channel that keeps failing.
    'max_backoff_seconds' => 3600,

    // A reply still "sending" after this long is marked failed: its job was
    // lost, and nobody can say whether the platform got it.
    'reply_timeout_minutes' => 10,

];
