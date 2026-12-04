<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     *
     * Posts and the publishing engine. See docs/DATA-MODEL.md section 3.5
     * and docs/ARCHITECTURE.md section 5. `post_targets` is the table the
     * engine lives on: one row per channel per post, and every "later" is
     * its `due_at`. Nothing is kept only in the queue.
     */
    public function up(): void
    {
        Schema::create('posts', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignId('team_id')->constrained()->cascadeOnDelete();
            $table->foreignId('author_id')->nullable()->constrained('users')->nullOnDelete();
            // web | api | mcp | flow | series | batch
            $table->string('origin')->default('web');
            // draft | scheduled | publishing | published | partial | failed. Written by SettlePost only.
            $table->string('status')->default('draft');
            // The base caption for every target without its own.
            $table->text('body')->nullable();
            // Post level options: `chain` (thread parts) and `after_publish`.
            $table->json('options')->nullable();
            $table->json('metadata')->nullable();
            // draft | now | at
            $table->string('schedule_mode')->default('draft');
            // Earliest target, in UTC.
            $table->timestampTz('scheduled_at')->nullable();
            // The IANA timezone the person picked the time in.
            $table->string('timezone')->nullable();
            $table->timestampTz('published_at')->nullable();
            // scheduled_at, else published_at, else created_at: what Plan sorts by.
            $table->timestampTz('sort_at')->nullable();
            // Optimistic lock for autosave.
            $table->unsignedInteger('revision')->default(0);
            $table->softDeletesTz();
            $table->timestamps();

            $table->index(['team_id', 'status', 'scheduled_at']);
            $table->index(['team_id', 'sort_at', 'id']);
            $table->index(['team_id', 'updated_at']);
        });

        Schema::create('post_targets', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignId('team_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('post_id')->constrained('posts')->cascadeOnDelete();
            $table->foreignUuid('channel_id')->constrained('channels')->cascadeOnDelete();
            $table->string('platform');
            // A key of the connector manifest's post types (feed, article, ...).
            $table->string('post_type')->default('feed');
            // draft | scheduled | queued | publishing | processing | retrying | published | failed | removed
            $table->string('status')->default('draft');
            $table->text('body_override')->nullable();
            // false = the post's media; true + no rows = no media for this channel.
            $table->boolean('has_media_override')->default(false);
            $table->json('options')->nullable();
            // The time the person wants. The engine never changes it.
            $table->timestampTz('scheduled_at')->nullable();
            // true = this channel has its own time, apart from the post's.
            $table->boolean('has_time_override')->default(false);
            // When the engine acts next (publish, retry, poll). Null while held for a channel.
            $table->timestampTz('due_at')->nullable();
            // Why a scheduled target waits: see App\Enums\HoldReason.
            $table->string('hold_reason')->nullable();
            $table->timestampTz('held_at')->nullable();
            // Attempts that used the retry budget.
            $table->unsignedSmallInteger('attempts')->default(0);
            // New on every claim; a job without the current token can do nothing.
            $table->uuid('lease_token')->nullable();
            $table->timestampTz('lease_expires_at')->nullable();
            $table->timestampTz('claimed_at')->nullable();
            $table->timestampTz('processing_since')->nullable();
            $table->timestampTz('published_at')->nullable();
            $table->text('external_id')->nullable();
            $table->text('external_url')->nullable();
            // retry | reconnect_required | user_error
            $table->string('error_class')->nullable();
            $table->string('error_code')->nullable();
            $table->text('error_message')->nullable();
            $table->json('error_detail')->nullable();
            // First day of the quota month this target reserved.
            $table->date('usage_period')->nullable();
            // When the author was told about the current failure or hold.
            $table->timestampTz('notified_at')->nullable();
            $table->timestampTz('removed_at')->nullable();
            $table->timestamps();

            $table->unique(['post_id', 'channel_id']);
            // The dispatcher's two questions.
            $table->index(['status', 'due_at']);
            $table->index(['status', 'lease_expires_at']);
            $table->index(['channel_id', 'status']);
            $table->index(['channel_id', 'published_at']);
            $table->index(['team_id', 'status', 'scheduled_at']);
        });

        Schema::create('post_media', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignId('team_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('post_id')->constrained('posts')->cascadeOnDelete();
            // Null = the post's own media; set = this channel's override.
            $table->foreignUuid('post_target_id')->nullable()->constrained('post_targets')->cascadeOnDelete();
            // `media.id`. No foreign key: the media library is its own module.
            $table->uuid('media_id');
            // 0 = the post itself; n = the n-th follow-up part of a thread.
            $table->unsignedSmallInteger('part')->default(0);
            $table->unsignedSmallInteger('position')->default(0);
            $table->text('alt_text')->nullable();
            $table->timestamps();

            $table->index(['post_id', 'post_target_id', 'part', 'position']);
            $table->index('media_id');
        });

        Schema::create('publish_attempts', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignId('team_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('post_target_id')->constrained('post_targets')->cascadeOnDelete();
            $table->unsignedSmallInteger('attempt_no');
            // schedule | retry_auto | recovery | poll
            $table->string('trigger');
            // published | waiting | retry | held | failed | lost_lease
            $table->string('outcome')->nullable();
            $table->string('error_kind')->nullable();
            $table->string('error_code')->nullable();
            $table->text('error_message')->nullable();
            $table->unsignedSmallInteger('http_status')->nullable();
            $table->string('worker')->nullable();
            $table->timestampTz('started_at');
            $table->timestampTz('finished_at')->nullable();

            $table->unique(['post_target_id', 'attempt_no']);
            $table->index('started_at');
        });

        Schema::create('publish_steps', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignId('team_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('post_target_id')->constrained('post_targets')->cascadeOnDelete();
            // Stable: media:0:upload, create_record, thread:2, ...
            $table->string('step_key');
            $table->unsignedSmallInteger('seq')->default(0);
            // false = running it twice could post twice.
            $table->boolean('repeatable')->default(true);
            // started | waiting | succeeded | failed
            $table->string('status');
            // Platform IDs to reuse when resuming.
            $table->json('result')->nullable();
            $table->unsignedSmallInteger('attempt_no')->default(1);
            $table->timestampTz('started_at');
            $table->timestampTz('finished_at')->nullable();

            $table->unique(['post_target_id', 'step_key']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('publish_steps');
        Schema::dropIfExists('publish_attempts');
        Schema::dropIfExists('post_media');
        Schema::dropIfExists('post_targets');
        Schema::dropIfExists('posts');
    }
};
