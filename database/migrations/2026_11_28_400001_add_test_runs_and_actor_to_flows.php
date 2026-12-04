<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     *
     * Flows: who a flow acts as, test runs, retries, and runs that wait for
     * a free place under the hourly limit instead of being skipped.
     */
    public function up(): void
    {
        Schema::table('flows', function (Blueprint $table) {
            // The member the flow acts as. Null = whoever made it (`created_by`).
            $table->foreignId('acts_as')->nullable()->constrained('users')->nullOnDelete();
        });

        Schema::table('flow_runs', function (Blueprint $table) {
            // Started by a member with "Test run": never counted on the flow, never sent as a webhook event.
            $table->boolean('is_test')->default(false);
            // A test that only says what each action would do.
            $table->boolean('dry_run')->default(false);
            // When the run took its place under the hourly limit. Null = it still waits for one.
            $table->timestampTz('admitted_at')->nullable();
            // How often a member pressed "Retry" on it.
            $table->unsignedSmallInteger('retries')->default(0);

            $table->index(['flow_id', 'admitted_at']);
        });

        // Every run that exists took its place when it was written.
        DB::table('flow_runs')->whereNull('admitted_at')->update(['admitted_at' => DB::raw('created_at')]);
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('flow_runs', function (Blueprint $table) {
            $table->dropIndex(['flow_id', 'admitted_at']);
            $table->dropColumn(['is_test', 'dry_run', 'admitted_at', 'retries']);
        });

        Schema::table('flows', function (Blueprint $table) {
            $table->dropConstrainedForeignId('acts_as');
        });
    }
};
