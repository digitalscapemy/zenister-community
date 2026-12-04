<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     *
     * The workspace media library. See docs/DATA-MODEL.md section 3.4.
     * `media_upload_links` (browser upload links for API and MCP clients)
     * comes with the API phase; `media.upload_link_id` is added then.
     */
    public function up(): void
    {
        Schema::create('media', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignId('team_id')->constrained()->cascadeOnDelete();
            $table->foreignId('uploaded_by')->nullable()->constrained('users')->nullOnDelete();
            // upload | url_import | rss | upload_link | batch
            $table->string('origin')->default('upload');
            // image | video | gif | document
            $table->string('kind');
            // awaiting_upload | processing | ready | failed
            $table->string('status')->default('awaiting_upload');
            // Random, unguessable key of the object in storage.
            $table->string('storage_key')->unique();
            $table->string('original_name');
            // Read from the file's bytes once uploaded; the client's claim until then.
            $table->string('mime');
            // Counts towards the plan's storage. The declared size until the file is checked.
            $table->unsignedBigInteger('size_bytes');
            // SHA-256 of the stored file.
            $table->string('checksum', 64)->nullable();
            $table->unsignedInteger('width')->nullable();
            $table->unsignedInteger('height')->nullable();
            $table->unsignedInteger('duration_ms')->nullable();
            // codec, fps, bitrate, audio, orientation, what was stripped
            $table->json('probe')->nullable();
            // Not in DATA-MODEL: the library's default alt text. A post may override it.
            $table->text('alt_text')->nullable();
            // Multipart upload ID while awaiting_upload.
            $table->string('upload_id')->nullable();
            $table->timestampTz('upload_expires_at')->nullable();
            // unsupported_format | corrupt_file | too_large | storage_full | upload_incomplete
            $table->string('error_code')->nullable();
            $table->boolean('livemode')->default(true);
            $table->timestampTz('last_used_at')->nullable();
            $table->timestampTz('deleted_at')->nullable();
            $table->timestamps();

            $table->index(['team_id', 'created_at']);
            $table->index(['team_id', 'checksum']);
            $table->index(['status', 'upload_expires_at']);
            $table->index('deleted_at');
        });

        // Derived files: thumbnail, poster, and later per-platform transcodes.
        Schema::create('media_variants', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('media_id')->constrained('media')->cascadeOnDelete();
            // thumb | poster | ig_reel_h264 | bsky_image | ...
            $table->string('profile');
            // pending | ready | failed
            $table->string('status')->default('pending');
            $table->string('storage_key')->nullable();
            $table->string('mime')->nullable();
            $table->unsignedBigInteger('size_bytes')->nullable();
            $table->unsignedInteger('width')->nullable();
            $table->unsignedInteger('height')->nullable();
            $table->unsignedInteger('duration_ms')->nullable();
            $table->string('error_code')->nullable();
            $table->timestamps();

            // Makes creating a variant idempotent.
            $table->unique(['media_id', 'profile']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('media_variants');
        Schema::dropIfExists('media');
    }
};
