<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     *
     * Insights: what each channel and each published post did, one row per
     * day. See docs/DATA-MODEL.md section 3.7.
     *
     * A day is a day in the workspace's timezone. A metric the platform
     * does not report is NULL, never 0. Neither snapshot table points at
     * `channels` with a foreign key: the history outlives the channel.
     *
     * The docs plan monthly partitions. These are plain tables on both
     * Postgres and SQLite: the primary keys already start with the owner
     * and end with the day, so range reads stay index scans, and
     * partitions can be added later without changing a query.
     */
    public function up(): void
    {
        Schema::create('channel_metrics_daily', function (Blueprint $table) {
            $table->uuid('channel_id');
            $table->date('day');
            $table->foreignId('team_id')->constrained()->cascadeOnDelete();
            $table->string('platform');
            // The level at the end of the day; the others are what happened during the day.
            $table->bigInteger('followers')->nullable();
            $table->bigInteger('impressions')->nullable();
            $table->bigInteger('reach')->nullable();
            $table->bigInteger('engagement')->nullable();
            $table->bigInteger('clicks')->nullable();
            // likes, comments, shares, saves and platform specific numbers; `derived` lists metrics summed from posts.
            $table->json('breakdown')->nullable();
            // false = the platform may still correct this day.
            $table->boolean('is_final')->default(false);
            $table->timestampTz('synced_at');

            $table->primary(['channel_id', 'day']);
            $table->index(['team_id', 'day']);
        });

        Schema::create('post_metrics_daily', function (Blueprint $table) {
            $table->uuid('post_target_id');
            $table->date('day');
            $table->foreignId('team_id')->constrained()->cascadeOnDelete();
            $table->uuid('channel_id');
            // Totals since the post went out, as they stood on this day.
            $table->bigInteger('impressions')->nullable();
            $table->bigInteger('reach')->nullable();
            $table->bigInteger('engagement')->nullable();
            $table->bigInteger('clicks')->nullable();
            $table->bigInteger('video_views')->nullable();
            $table->json('breakdown')->nullable();
            $table->timestampTz('synced_at');

            $table->primary(['post_target_id', 'day']);
            $table->index(['channel_id', 'day']);
            $table->index(['team_id', 'day']);
        });

        // Where the sync of each channel stands. One row per channel.
        Schema::create('insights_sync_states', function (Blueprint $table) {
            $table->uuid('channel_id')->primary();
            $table->foreignId('team_id')->constrained()->cascadeOnDelete();
            $table->string('platform');
            // pending | ok | failed | rate_limited | missing_scope | reconnect
            $table->string('status')->default('pending');
            $table->timestampTz('last_synced_at')->nullable();
            $table->timestampTz('last_attempt_at')->nullable();
            // The last "refresh now" someone asked for (rate limit per channel).
            $table->timestampTz('requested_at')->nullable();
            // Do not call the platform before this (it asked us to wait).
            $table->timestampTz('retry_at')->nullable();
            // The last workspace day that was written.
            $table->date('synced_through')->nullable();
            $table->text('last_error')->nullable();
            $table->timestamps();

            $table->index(['team_id', 'status']);
            $table->index('last_synced_at');
        });

        Schema::table('post_targets', function (Blueprint $table) {
            // The newest numbers of the post, so lists do not read the daily table.
            $table->json('metrics_latest')->nullable();
            $table->timestampTz('metrics_synced_at')->nullable();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('post_targets', function (Blueprint $table) {
            $table->dropColumn(['metrics_latest', 'metrics_synced_at']);
        });

        Schema::dropIfExists('insights_sync_states');
        Schema::dropIfExists('post_metrics_daily');
        Schema::dropIfExists('channel_metrics_daily');
    }
};
