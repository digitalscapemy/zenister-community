<?php

use Database\Seeders\PlanSeeder;
use Illuminate\Database\Migrations\Migration;

return new class extends Migration
{
    /**
     * Creator and Professional are decided (owner, 2026-11-27), so every
     * database gets them, not only one that ran `db:seed`. A plan that
     * already exists is left exactly as it is (PlanSeeder::seedPaidPlans).
     */
    public function up(): void
    {
        // Tests start from the free plan alone and make the plans they need
        // (tests/Feature/Billing/BillingWorld.php).
        if (app()->runningUnitTests()) {
            return;
        }

        (new PlanSeeder)->seedPaidPlans();
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        //
    }
};
