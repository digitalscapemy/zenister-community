<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     *
     * Every post a channel has on its platform, whether it went out through
     * Zenister or was made in the platform's own app, back to the first
     * one, with its newest numbers. Filled by App\Actions\Insights\SyncChannelPosts:
     * once from the start (the backfill), then new posts as they appear and
     * their numbers refreshed hourly while young, weekly once old.
     *
     * Like the snapshot tables it does not point at `channels` with a
     * foreign key: the history outlives the channel. A number the platform
     * does not report is NULL, never 0.
     */
    public function up(): void
    {
        Schema::create('channel_posts', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignId('team_id')->constrained()->cascadeOnDelete();
            $table->uuid('channel_id');
            $table->string('platform');
            // The platform's own ID of the post.
            $table->string('external_id');
            // Set when the post went out through Zenister.
            $table->uuid('post_target_id')->nullable();
            // post | quote | repost | reply
            $table->string('kind')->default('post');
            $table->string('media_type')->nullable();
            $table->text('text')->nullable();
            $table->text('permalink')->nullable();
            $table->timestampTz('published_at');

            // Totals since the post went out, as they stood at metrics_synced_at.
            $table->bigInteger('impressions')->nullable();
            $table->bigInteger('reach')->nullable();
            $table->bigInteger('engagement')->nullable();
            $table->bigInteger('clicks')->nullable();
            $table->bigInteger('video_views')->nullable();
            $table->bigInteger('likes')->nullable();
            $table->bigInteger('comments')->nullable();
            $table->bigInteger('shares')->nullable();
            $table->json('breakdown')->nullable();
            $table->timestampTz('metrics_synced_at')->nullable();
            $table->timestamps();

            $table->unique(['channel_id', 'external_id']);
            $table->index(['channel_id', 'published_at']);
            $table->index(['team_id', 'published_at']);
            $table->index(['channel_id', 'metrics_synced_at']);
            $table->index('post_target_id');
        });

        Schema::table('insights_sync_states', function (Blueprint $table) {
            // Where the backfill of every post stands: the platform's cursor for the next page.
            $table->text('history_cursor')->nullable();
            $table->timestampTz('history_started_at')->nullable();
            // Set once the backfill reached the channel's first post.
            $table->timestampTz('history_completed_at')->nullable();
            // The last look for posts newer than the ones stored.
            $table->timestampTz('history_checked_at')->nullable();
            $table->text('history_error')->nullable();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('insights_sync_states', function (Blueprint $table) {
            $table->dropColumn(['history_cursor', 'history_started_at', 'history_completed_at', 'history_checked_at', 'history_error']);
        });

        Schema::dropIfExists('channel_posts');
    }
};
