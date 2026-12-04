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
     * Connected social accounts. See docs/DATA-MODEL.md section 3.3:
     * `channels` holds no secrets; the tokens live 1:1 in
     * `channel_credentials`, so a channel list never loads them and the
     * refresh row lock never collides with channel updates.
     */
    public function up(): void
    {
        Schema::create('channels', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignId('team_id')->constrained()->cascadeOnDelete();
            // facebook, instagram, ... (see App\Connectors\ConnectorCatalog)
            $table->string('platform');
            // The developer app that issued this channel's tokens.
            $table->foreignUuid('connector_app_id')->nullable()->constrained('connector_apps')->nullOnDelete();
            // The account's ID on the platform.
            $table->string('external_id');
            // page | profile | business | channel | group | blog | location
            $table->string('kind')->default('profile');
            $table->string('name');
            $table->string('handle')->nullable();
            $table->text('avatar_url')->nullable();
            $table->text('profile_url')->nullable();
            // active | reconnect_required | paused | disconnected
            $table->string('status')->default('active');
            // Catalogue code: token_revoked, token_expired, bot_removed, ...
            $table->string('status_reason')->nullable();
            // Scopes the platform really granted.
            $table->json('scopes')->nullable();
            // Not secret: instance host, account limits, API root.
            $table->json('metadata')->nullable();
            $table->timestampTz('rate_limited_until')->nullable();
            $table->unsignedInteger('consecutive_failures')->default(0);
            $table->timestampTz('last_published_at')->nullable();
            $table->timestampTz('last_health_check_at')->nullable();
            $table->text('last_health_error')->nullable();
            $table->unsignedInteger('position')->default(0);
            $table->foreignId('connected_by')->nullable()->constrained('users')->nullOnDelete();
            // Disconnecting is soft: post history and insights stay.
            $table->timestampTz('disconnected_at')->nullable();
            $table->timestamps();

            $table->index(['team_id', 'status']);
            // Routes incoming webhooks to a channel.
            $table->index(['platform', 'external_id']);
        });

        DB::statement('CREATE UNIQUE INDEX channels_account_unique ON channels (team_id, platform, external_id) WHERE disconnected_at IS NULL');

        Schema::create('channel_credentials', function (Blueprint $table) {
            $table->foreignUuid('channel_id')->primary()->constrained('channels')->cascadeOnDelete();
            // Encrypted with APP_KEY (Eloquent `encrypted` casts).
            $table->text('access_token')->nullable();
            $table->text('refresh_token')->nullable();
            // Encrypted JSON of extra secrets (application password user, ...).
            $table->text('extra')->nullable();
            $table->timestampTz('expires_at')->nullable();
            $table->timestampTz('refresh_expires_at')->nullable();
            // false = the channel must be reconnected when the token expires.
            $table->boolean('refreshable')->default(false);
            // When the proactive refresh should run.
            $table->timestampTz('next_refresh_at')->nullable();
            // Goes up on every refresh; detects concurrent refreshes.
            $table->unsignedInteger('version')->default(1);
            $table->unsignedSmallInteger('refresh_failures')->default(0);
            $table->text('last_refresh_error')->nullable();
            $table->timestampTz('last_refreshed_at')->nullable();
            $table->timestamps();

            $table->index('next_refresh_at');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('channel_credentials');
        Schema::dropIfExists('channels');
    }
};
