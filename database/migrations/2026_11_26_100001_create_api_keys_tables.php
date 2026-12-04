<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     *
     * The public API (docs/API.md sections 1.2, 1.3 and 1.8): keys, the
     * memory behind `Idempotency-Key`, and which posts were made in test mode.
     */
    public function up(): void
    {
        Schema::create('api_keys', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignId('team_id')->constrained()->cascadeOnDelete();
            // The member the key acts as. A key never does more than this member's role allows.
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('name', 100);
            // false = a `zen_test_` key: publishing is simulated.
            $table->boolean('livemode')->default(true);
            // The start and the end of the key, to tell keys apart. Never enough to use it.
            $table->string('token_prefix', 20);
            $table->string('token_last_four', 4);
            // SHA-256 of the whole key. The key itself is shown once and never stored.
            $table->char('token_hash', 64)->unique();
            // List of scope names, e.g. ["posts:read", "posts:write"].
            $table->json('scopes');
            $table->timestampTz('expires_at')->nullable();
            $table->timestampTz('last_used_at')->nullable();
            $table->string('last_used_ip', 45)->nullable();
            $table->timestampTz('revoked_at')->nullable();
            $table->foreignId('revoked_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index(['team_id', 'revoked_at', 'created_at']);
        });

        Schema::create('api_idempotency_keys', function (Blueprint $table) {
            $table->id();
            $table->foreignId('team_id')->constrained()->cascadeOnDelete();
            // Test keys and live keys never see each other's answers.
            $table->boolean('livemode')->default(true);
            $table->string('key', 255);
            $table->string('method', 10);
            $table->string('path', 255);
            // SHA-256 of the request body: the same key with another body is refused.
            $table->char('request_hash', 64);
            // null while the first request is still running.
            $table->unsignedSmallInteger('response_status')->nullable();
            $table->longText('response_body')->nullable();
            $table->timestampTz('locked_until')->nullable();
            $table->timestampTz('expires_at')->index();
            $table->timestampTz('created_at')->useCurrent();

            $table->unique(['team_id', 'livemode', 'method', 'path', 'key']);
        });

        Schema::table('posts', function (Blueprint $table) {
            // false = made with a test key: never sent to a platform, and only test keys see it.
            $table->boolean('livemode')->default(true);
            // The API key that made the post, when one did. No foreign key: a post outlives its key.
            $table->uuid('api_key_id')->nullable();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('posts', function (Blueprint $table) {
            $table->dropColumn(['livemode', 'api_key_id']);
        });

        Schema::dropIfExists('api_idempotency_keys');
        Schema::dropIfExists('api_keys');
    }
};
