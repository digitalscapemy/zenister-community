<?php

use App\Models\TeamInvitation;
use App\Support\Cloud;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schedule;

Schedule::call(function () {
    TeamInvitation::query()
        ->whereNotNull('expires_at')
        ->where('expires_at', '<', now())
        ->delete();
})->daily()->description('Delete expired team invitations');

// The public API remembers an Idempotency-Key for 24 hours (docs/API.md 1.8).
Schedule::call(fn () => DB::table('api_idempotency_keys')->where('expires_at', '<', now())->delete())
    ->hourly()
    ->description('Delete expired API idempotency keys');

// Channel tokens: refresh the ones close to expiring, and flag the ones
// that ran out and cannot renew themselves.
Schedule::command('channels:refresh-tokens')->everyFiveMinutes()->withoutOverlapping();

// Media: deleted files leave storage after a week, unfinished uploads after a day.
Schedule::command('media:prune')->dailyAt('03:30')->withoutOverlapping();

// The publishing engine's clock: claims every post target that is due and
// queues a job for it. Postgres is the source of truth, so a missed minute
// is made up for by the next one.
Schedule::command('posts:dispatch')->everyMinute()->withoutOverlapping(5);

// Repeating posts: write the occurrences of the coming weeks ahead of time.
Schedule::command('series:materialise')->hourly()->withoutOverlapping();

// Batch mode: carries on scheduling runs whose job was lost or died.
Schedule::command('batches:resume')->everyTwoMinutes()->withoutOverlapping(5);

// Each connected channel is checked against its platform about once a day.
Schedule::command('channels:check-health')->hourly()->withoutOverlapping();

// Insights: queues the daily sync of channel and post numbers. Hourly, so
// the syncs spread out and every workspace day gets one in any timezone.
Schedule::command('insights:sync')->hourlyAt(20)->withoutOverlapping();

// Insights: every post of a channel back to the first, and their numbers
// (young posts hourly, older ones weekly). A run per channel does a slice.
Schedule::command('insights:posts')->everyFiveMinutes()->withoutOverlapping();

// Insights: deletes daily rows older than the longest history any plan allows.
Schedule::command('insights:prune')->dailyAt('04:10')->withoutOverlapping();

// Inbox: queues the pulls (comments, messages, reviews, mentions) that are
// due for each channel. The fallback for every source, webhook or not.
Schedule::command('inbox:sync')->everyMinute()->withoutOverlapping(5);

// Outbound webhooks: queues retries whose job was lost, switches off
// endpoints that kept failing for days, and deletes deliveries after 30 days.
Schedule::command('webhooks:work')->everyMinute()->withoutOverlapping(5);

// MCP and connected apps: OAuth tokens and codes that were revoked or ran out leave the database.
Schedule::command('passport:purge')->dailyAt('03:10')->withoutOverlapping();

// Retention (PDPA): old inbox conversations, audit entries, publish attempts, finished batches,
// notifications, upload links and data exports are deleted after the days in config/retention.php.
Schedule::command('retention:prune')->dailyAt('04:40')->withoutOverlapping();

// Workspaces deleted more than an hour ago whose purge job was lost: queue it again.
Schedule::command('workspaces:purge-deleted')->hourlyAt(50)->withoutOverlapping();

// Flows: the clock of delayed actions (a run waits in Postgres until its
// time comes) and the safety net for runs whose job was lost.
Schedule::command('flows:run')->everyMinute()->withoutOverlapping(5);

// Flows: checks the RSS and Atom feeds that are due for new items.
Schedule::command('flows:poll-sources')->everyFiveMinutes()->withoutOverlapping(10);

// Billing's clock: renews CHIP subscriptions (Stripe renews its own), retries
// failed payments, ends trials and plans whose time is up, closes checkouts
// nobody finished. Decided from the database, so a missed run is made up for.
// Off on a self-hosted copy (App\Support\Cloud).
Schedule::command('billing:run')->everyFiveMinutes()->withoutOverlapping(10)->when(fn () => Cloud::billingEnabled());
