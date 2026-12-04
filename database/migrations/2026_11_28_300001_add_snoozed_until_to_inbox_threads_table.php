<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     *
     * Snooze: an open conversation with `snoozed_until` in the future is
     * out of the Open list until that moment. No job brings it back: the
     * list compares the column with the clock. Cleared when the person
     * writes again, and when someone opens the conversation after it came
     * back.
     */
    public function up(): void
    {
        Schema::table('inbox_threads', function (Blueprint $table) {
            $table->timestampTz('snoozed_until')->nullable()->after('status');
            $table->foreignId('snoozed_by')->nullable()->after('snoozed_until')->constrained('users')->nullOnDelete();

            $table->index(['team_id', 'status', 'snoozed_until']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('inbox_threads', function (Blueprint $table) {
            $table->dropIndex(['team_id', 'status', 'snoozed_until']);
            $table->dropConstrainedForeignId('snoozed_by');
            $table->dropColumn('snoozed_until');
        });
    }
};
