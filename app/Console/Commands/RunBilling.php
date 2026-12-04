<?php

namespace App\Console\Commands;

use App\Billing\Subscriptions;
use App\Entitlements\PlanEnforcement;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Schema;

#[Signature('billing:run')]
#[Description('Renew CHIP subscriptions, retry failed payments, end trials and plans whose time is up, close unfinished checkouts, and about once an hour bring every workspace in line with its plan')]
class RunBilling extends Command
{
    /**
     * Runs every five minutes (routes/console.php). Everything it does is
     * decided from the database, so a missed run is made up for by the next
     * one and an extra run changes nothing.
     */
    public function handle(Subscriptions $subscriptions, PlanEnforcement $plans): int
    {
        // The scheduler may start before the billing tables are migrated.
        if (! Schema::hasTable('billing_checkouts')) {
            $this->warn('Billing tables are not migrated yet.');

            return self::SUCCESS;
        }

        $done = $subscriptions->tick();

        // A plan change brings its workspace in line right away (PlanEnforcement). This is
        // the net for what has no event: an admin's override that ran out, a plan whose
        // numbers were edited. Once an hour is often enough, whichever run gets there first.
        if (Cache::add('billing:plan-enforcement-sweep', true, now()->addMinutes(55))) {
            $done['workspaces_brought_in_line'] = $plans->sweep();
        }

        $this->info(collect($done)->map(fn (int $count, string $what): string => "{$what}: {$count}")->implode(', '));

        return self::SUCCESS;
    }
}
