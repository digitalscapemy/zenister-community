<?php

use Database\Seeders\PlanSeeder;
use Illuminate\Database\Migrations\Migration;

return new class extends Migration
{
    /**
     * Run the migrations.
     *
     * Creates the default plan and puts every existing team on it. The plan
     * definition lives in PlanSeeder; the seeder is safe to run repeatedly.
     */
    public function up(): void
    {
        (new PlanSeeder)->run();
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        // Plans and subscriptions go away with their tables.
    }
};
