<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     *
     * Flows: one trigger, optional conditions, one or more actions. See
     * docs/DATA-MODEL.md section 3.8 and docs/ARCHITECTURE.md section 7.3.
     * `flow_runs` is both the log of every run and the state of the runs
     * that wait for a delayed action: every "later" is its `resume_at`.
     * `sources` are the RSS/Atom feeds that can trigger a flow.
     */
    public function up(): void
    {
        Schema::create('sources', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignId('team_id')->constrained()->cascadeOnDelete();
            // rss (covers Atom too). Other kinds can follow.
            $table->string('kind')->default('rss');
            $table->text('url');
            // SHA-256 of the address: what the unique index is on.
            $table->string('url_hash', 64);
            $table->string('title')->nullable();
            $table->text('site_url')->nullable();
            // active | failing
            $table->string('status')->default('active');
            // For conditional requests.
            $table->text('etag')->nullable();
            $table->text('last_modified')->nullable();
            // Set once the items that were already in the feed are marked as seen.
            $table->timestampTz('baselined_at')->nullable();
            $table->unsignedInteger('poll_interval_seconds')->default(900);
            $table->timestampTz('next_poll_at')->nullable();
            $table->timestampTz('lease_expires_at')->nullable();
            $table->timestampTz('last_polled_at')->nullable();
            $table->timestampTz('last_item_at')->nullable();
            $table->unsignedSmallInteger('failures')->default(0);
            $table->text('last_error')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->unique(['team_id', 'url_hash']);
            $table->index(['status', 'next_poll_at']);
        });

        Schema::create('source_items', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignId('team_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('source_id')->constrained('sources')->cascadeOnDelete();
            // SHA-256 of the item's GUID, else of its link.
            $table->string('guid_hash', 64);
            $table->text('url')->nullable();
            $table->text('title')->nullable();
            $table->text('summary')->nullable();
            $table->string('author')->nullable();
            $table->text('image_url')->nullable();
            $table->timestampTz('published_at')->nullable();
            // false = it was in the feed before the source was added, or is older than the source.
            $table->boolean('triggered')->default(false);
            $table->timestamps();

            $table->unique(['source_id', 'guid_hash']);
            $table->index(['source_id', 'created_at']);
        });

        Schema::create('flows', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignId('team_id')->constrained()->cascadeOnDelete();
            $table->string('name');
            // The ready-made recipe it started from, if any.
            $table->string('recipe_key')->nullable();
            // active | paused | errored (paused by Zenister after repeated failures)
            $table->string('status')->default('paused');
            // source_item_found | post_published | post_failed | message_keyword_matched
            $table->string('trigger_type');
            $table->json('trigger_config')->nullable();
            // List of conditions, all of which must hold.
            $table->json('conditions')->nullable();
            // Ordered list of actions.
            $table->json('actions');
            // Signs the "call a webhook" action. Encrypted by the model.
            $table->text('signing_secret')->nullable();
            // Goes up on every edit; a run records the version it used.
            $table->unsignedInteger('version')->default(1);
            $table->unsignedInteger('run_count')->default(0);
            $table->timestampTz('last_run_at')->nullable();
            $table->string('last_run_status')->nullable();
            // The fuse: runs that failed in a row.
            $table->unsignedSmallInteger('consecutive_failures')->default(0);
            $table->text('paused_reason')->nullable();
            // The flow acts as this member.
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->softDeletesTz();
            $table->timestamps();

            $table->index(['team_id', 'status']);
            $table->index(['trigger_type', 'status']);
        });

        Schema::create('flow_runs', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignId('team_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('flow_id')->constrained('flows')->cascadeOnDelete();
            $table->unsignedInteger('flow_version')->default(1);
            // What set it off (item, target, message). One run per flow and key.
            $table->string('trigger_key');
            // Who the run is about (a comment's author), for "once per person" rules.
            $table->string('subject_key')->nullable();
            // How many flows deep the thing that set it off already was.
            $table->unsignedSmallInteger('depth')->default(0);
            // pending | running | waiting | succeeded | failed | skipped
            $table->string('status')->default('pending');
            // The trigger's data: variables, facts and IDs.
            $table->json('context');
            // The actions as they were when the run started.
            $table->json('actions');
            // One entry per action: status, output, error, times.
            $table->json('steps')->nullable();
            $table->unsignedSmallInteger('current_step')->default(0);
            // When the dispatcher picks the run up (again).
            $table->timestampTz('resume_at')->nullable();
            $table->timestampTz('lease_expires_at')->nullable();
            // Why it was skipped or failed, in a sentence.
            $table->text('error')->nullable();
            $table->timestampTz('started_at')->nullable();
            $table->timestampTz('finished_at')->nullable();
            $table->timestamps();

            $table->unique(['flow_id', 'trigger_key']);
            $table->index(['status', 'resume_at']);
            $table->index(['flow_id', 'created_at']);
            $table->index(['flow_id', 'subject_key', 'created_at']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('flow_runs');
        Schema::dropIfExists('flows');
        Schema::dropIfExists('source_items');
        Schema::dropIfExists('sources');
    }
};
