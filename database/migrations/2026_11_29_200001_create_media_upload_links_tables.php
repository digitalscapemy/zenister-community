<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     *
     * Hosted media upload links (docs/API.md E15, E16): a page a person
     * opens without signing in, to drop files into a workspace's media
     * library. Made by an API key or by an MCP client.
     */
    public function up(): void
    {
        Schema::create('media_upload_links', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignId('team_id')->constrained()->cascadeOnDelete();
            // The member the files are uploaded as: the key's member, or the MCP user.
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            // The API key that made the link. A link dies with its key.
            $table->foreignUuid('api_key_id')->nullable()->constrained('api_keys')->nullOnDelete();
            // "api" or "mcp".
            $table->string('created_via', 10);
            // The connected app's name, for a link made through MCP.
            $table->string('client_name', 100)->nullable();
            // false = made by a `zen_test_` key: the files are test files.
            $table->boolean('livemode')->default(true);
            // SHA-256 of the token in the link. The token itself is shown once and never stored.
            $table->char('token_hash', 64)->unique();
            $table->unsignedSmallInteger('max_files');
            $table->unsignedBigInteger('max_total_bytes');
            $table->timestampTz('expires_at');
            $table->timestampTz('opened_at')->nullable();
            // Set when the person says they are done, or the last file arrived: the link is used up.
            $table->timestampTz('completed_at')->nullable();
            $table->timestamps();

            $table->index(['team_id', 'created_at']);
        });

        Schema::create('media_upload_link_files', function (Blueprint $table) {
            $table->id();
            $table->foreignUuid('upload_link_id')->constrained('media_upload_links')->cascadeOnDelete();
            $table->foreignUuid('media_id')->constrained('media')->cascadeOnDelete();
            $table->timestampTz('created_at')->useCurrent();

            $table->unique(['upload_link_id', 'media_id']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('media_upload_link_files');
        Schema::dropIfExists('media_upload_links');
    }
};
