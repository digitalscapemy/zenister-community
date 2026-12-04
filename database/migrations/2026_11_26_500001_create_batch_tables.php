<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     *
     * Batch mode: many posts in one go. See docs/DATA-MODEL.md section 3.5
     * and docs/ARCHITECTURE.md section 6.3. A batch holds rows; a row that
     * is scheduled points at the ordinary post it became.
     */
    public function up(): void
    {
        Schema::create('batch_imports', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignId('team_id')->constrained()->cascadeOnDelete();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            // Who pressed "Schedule": the posts are created in this person's name.
            $table->foreignId('scheduled_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('name')->nullable();
            // csv | paste | grid
            $table->string('source')->default('grid');
            // Header of the import => the field it was read as.
            $table->json('column_map')->nullable();
            // What a row uses when it does not say: `channel_ids`.
            $table->json('defaults')->nullable();
            // The IANA timezone the rows' dates and times are read in.
            $table->string('timezone');
            // ready | scheduling | completed | failed
            $table->string('status')->default('ready');
            $table->unsignedInteger('total_rows')->default(0);
            $table->unsignedInteger('valid_rows')->default(0);
            $table->unsignedInteger('invalid_rows')->default(0);
            $table->unsignedInteger('scheduled_rows')->default(0);
            $table->unsignedInteger('failed_rows')->default(0);
            // How many rows the current (or last) scheduling run took on.
            $table->unsignedInteger('run_rows')->default(0);
            // Media link => the media file it was imported as, so a link is fetched once.
            $table->json('media_map')->nullable();
            $table->text('error')->nullable();
            $table->timestampTz('started_at')->nullable();
            // Last time a scheduling run made progress; old = the run stalled.
            $table->timestampTz('progress_at')->nullable();
            $table->timestampTz('completed_at')->nullable();
            $table->timestamps();

            $table->index(['team_id', 'created_at']);
        });

        Schema::create('batch_rows', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignId('team_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('batch_import_id')->constrained('batch_imports')->cascadeOnDelete();
            $table->unsignedInteger('row_no');
            // valid | invalid | queued | scheduled | failed
            $table->string('status')->default('invalid');
            // The row as the person sees and edits it.
            $table->json('data');
            // What is wrong with it: list of {severity, code, field, message, channel_id}.
            $table->json('issues')->nullable();
            // The post this row became. Set in the same transaction that creates the post.
            $table->foreignUuid('post_id')->nullable()->constrained('posts')->nullOnDelete();
            $table->timestamps();

            // A row number exists once per batch, so an import can be repeated safely.
            $table->unique(['batch_import_id', 'row_no']);
            $table->index(['batch_import_id', 'status']);
        });

        Schema::table('posts', function (Blueprint $table) {
            // The batch a post came from. No foreign key: deleting a batch keeps its posts.
            $table->uuid('batch_import_id')->nullable()->index();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('posts', function (Blueprint $table) {
            $table->dropIndex(['batch_import_id']);
            $table->dropColumn('batch_import_id');
        });

        Schema::dropIfExists('batch_rows');
        Schema::dropIfExists('batch_imports');
    }
};
