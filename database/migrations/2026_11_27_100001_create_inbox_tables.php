<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     *
     * The inbox. See docs/DATA-MODEL.md section 3.6: one thread model for
     * comments, direct messages, reviews and mentions, its messages (in and
     * out), the team's internal notes and saved replies.
     *
     * Differences from the document, on purpose for now: messages are not
     * partitioned (the tests run on SQLite), and the cursor of each pull
     * lives in `inbox_sync_states` rather than a table shared with Insights.
     */
    public function up(): void
    {
        Schema::create('inbox_threads', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignId('team_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('channel_id')->constrained('channels')->cascadeOnDelete();
            $table->string('platform');
            // comment | dm | review | mention
            $table->string('kind');
            // The conversation, top level comment or review on the platform.
            $table->string('external_thread_id');
            // Set when the comment is on a post published from Zenister.
            $table->foreignUuid('post_target_id')->nullable()->constrained('post_targets')->nullOnDelete();
            $table->string('external_post_id')->nullable();
            $table->text('external_post_url')->nullable();
            $table->text('post_excerpt')->nullable();
            // {id, name, handle, avatar_url, profile_url}
            $table->json('participant')->nullable();
            $table->string('participant_external_id')->nullable();
            // A copy of the name and handle, lower case, for search.
            $table->string('participant_search')->nullable();
            // open | done
            $table->string('status')->default('open');
            $table->foreignId('assignee_id')->nullable()->constrained('users')->nullOnDelete();
            // Reviews: 1 to 5.
            $table->unsignedTinyInteger('rating')->nullable();
            $table->unsignedInteger('unread_count')->default(0);
            $table->unsignedInteger('message_count')->default(0);
            $table->timestampTz('last_message_at');
            $table->timestampTz('last_inbound_at')->nullable();
            $table->text('last_message_preview')->nullable();
            // After this the platform refuses a reply (Meta's 24 hours).
            $table->timestampTz('reply_window_ends_at')->nullable();
            $table->text('external_url')->nullable();
            // What the connector needs to reply later.
            $table->json('platform_meta')->nullable();
            $table->timestamps();

            $table->unique(['channel_id', 'kind', 'external_thread_id']);
            $table->index(['team_id', 'status', 'last_message_at']);
            $table->index(['team_id', 'assignee_id', 'status']);
            $table->index(['team_id', 'updated_at']);
            $table->index('post_target_id');
        });

        Schema::create('inbox_messages', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignId('team_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('channel_id')->constrained('channels')->cascadeOnDelete();
            $table->foreignUuid('thread_id')->constrained('inbox_threads')->cascadeOnDelete();
            // The platform's ID. Null for a reply that has not been sent yet.
            $table->string('external_id')->nullable();
            $table->string('parent_external_id')->nullable();
            // in | out
            $table->string('direction');
            // Written by the channel's own account, in Zenister or anywhere else.
            $table->boolean('from_self')->default(false);
            $table->json('author')->nullable();
            $table->text('body');
            // [{type, url}]
            $table->json('attachments')->nullable();
            $table->boolean('hidden')->default(false);
            $table->boolean('liked')->default(false);
            // Replies sent from Zenister: pending | sent | failed.
            $table->string('delivery_status')->nullable();
            $table->string('error_class')->nullable();
            $table->string('error_code')->nullable();
            $table->text('error_message')->nullable();
            $table->foreignId('sent_by')->nullable()->constrained('users')->nullOnDelete();
            // web | api | mcp | flow
            $table->string('sent_via')->nullable();
            $table->text('external_url')->nullable();
            $table->json('platform_meta')->nullable();
            $table->timestampTz('sent_at');
            // Deleted on the platform.
            $table->timestampTz('removed_at')->nullable();
            $table->timestamps();

            // What makes webhook and polling store a message once. Unsent replies (null) do not collide.
            $table->unique(['channel_id', 'external_id']);
            $table->index(['thread_id', 'sent_at']);
            $table->index(['delivery_status', 'created_at']);
        });

        Schema::create('inbox_notes', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignId('team_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('thread_id')->constrained('inbox_threads')->cascadeOnDelete();
            $table->foreignId('author_id')->nullable()->constrained('users')->nullOnDelete();
            $table->text('body');
            $table->timestamps();

            $table->index(['thread_id', 'created_at']);
        });

        Schema::create('saved_replies', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignId('team_id')->constrained()->cascadeOnDelete();
            $table->string('title');
            // May hold {first_name}, {name} and {channel_name}.
            $table->text('body');
            $table->unsignedInteger('usage_count')->default(0);
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->unique(['team_id', 'title']);
        });

        Schema::create('inbox_sync_states', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('channel_id')->constrained('channels')->cascadeOnDelete();
            // An InboxKind, or `webhook` for the channel's webhook subscription.
            $table->string('stream');
            $table->json('cursor')->nullable();
            $table->timestampTz('last_synced_at')->nullable();
            $table->timestampTz('next_sync_at')->nullable();
            $table->unsignedInteger('failures')->default(0);
            $table->text('last_error')->nullable();
            // auth | rate_limited | transient | permanent | ...
            $table->string('last_error_kind')->nullable();
            $table->timestamps();

            $table->unique(['channel_id', 'stream']);
            $table->index('next_sync_at');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('inbox_sync_states');
        Schema::dropIfExists('saved_replies');
        Schema::dropIfExists('inbox_notes');
        Schema::dropIfExists('inbox_messages');
        Schema::dropIfExists('inbox_threads');
    }
};
