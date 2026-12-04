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
     * Queue slots and repeating posts. See docs/DATA-MODEL.md (`queue_slots`,
     * `post_series`) and docs/ARCHITECTURE.md section 6.
     *
     * Wall clock times ("09:00") are kept as text next to an IANA timezone,
     * so they read the same on SQLite and Postgres.
     */
    public function up(): void
    {
        Schema::create('queue_slots', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignId('team_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('channel_id')->constrained('channels')->cascadeOnDelete();
            // 1 (Monday) to 7 (Sunday), ISO 8601.
            $table->unsignedTinyInteger('weekday');
            // "HH:MM", read in the workspace's timezone.
            $table->string('local_time', 5);
            $table->boolean('active')->default(true);
            $table->timestamps();

            $table->unique(['channel_id', 'weekday', 'local_time']);
        });

        Schema::create('post_series', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignId('team_id')->constrained()->cascadeOnDelete();
            // The content every occurrence is written from: the input of App\Actions\Posts\SavePost.
            $table->json('template');
            // daily | weekly | monthly
            $table->string('frequency');
            // Every N days, weeks or months.
            $table->unsignedSmallInteger('interval')->default(1);
            // Weekly only: ISO weekdays, 1 (Monday) to 7 (Sunday).
            $table->json('weekdays')->nullable();
            // Monthly only: the day of the month; a shorter month uses its last day.
            $table->unsignedTinyInteger('month_day')->nullable();
            // "HH:MM" in `timezone`.
            $table->string('local_time', 5);
            // The workspace's timezone when the series was made.
            $table->string('timezone');
            $table->date('starts_on');
            $table->date('ends_on')->nullable();
            $table->unsignedInteger('max_occurrences')->nullable();
            $table->unsignedInteger('occurrences_created')->default(0);
            // Occurrences up to this instant have been dealt with.
            $table->timestampTz('materialized_until')->nullable();
            // active | paused | ended
            $table->string('status')->default('active');
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index(['status', 'materialized_until']);
            $table->index('team_id');
        });

        Schema::table('posts', function (Blueprint $table) {
            $table->foreignUuid('series_id')->nullable()->constrained('post_series')->nullOnDelete();
            // Which occurrence of the series this post is. Never changes, also when the post is moved.
            $table->timestampTz('occurrence_at')->nullable();
            // Edited, moved or unscheduled by hand: changes to the series leave it alone.
            $table->boolean('series_detached')->default(false);

            // One post per occurrence, deleted ones included: a skipped occurrence is not made again.
            $table->unique(['series_id', 'occurrence_at']);
        });

        Schema::table('post_targets', function (Blueprint $table) {
            // The queue slot this target sits in. Null = it has a time of its own.
            $table->timestampTz('slot_at')->nullable();
        });

        // Two live posts cannot share a slot of a channel. Drafts and failed
        // targets do not hold their slot. Same statement on SQLite and Postgres.
        DB::statement(
            'CREATE UNIQUE INDEX post_targets_channel_slot_unique ON post_targets (channel_id, slot_at) '
            ."WHERE slot_at IS NOT NULL AND status NOT IN ('draft', 'failed', 'removed')"
        );
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        DB::statement('DROP INDEX IF EXISTS post_targets_channel_slot_unique');

        Schema::table('post_targets', function (Blueprint $table) {
            $table->dropColumn('slot_at');
        });

        Schema::table('posts', function (Blueprint $table) {
            $table->dropUnique(['series_id', 'occurrence_at']);
            $table->dropConstrainedForeignId('series_id');
            $table->dropColumn(['occurrence_at', 'series_detached']);
        });

        Schema::dropIfExists('post_series');
        Schema::dropIfExists('queue_slots');
    }
};
