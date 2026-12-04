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
     * Admin side of the connectors. See docs/DATA-MODEL.md section 3.3:
     * `connectors` holds the switches per platform, `connector_apps` holds
     * the developer app credentials (encrypted, several per platform).
     */
    public function up(): void
    {
        Schema::create('connectors', function (Blueprint $table) {
            // facebook, instagram, ... (natural key, see App\Connectors\ConnectorCatalog)
            $table->string('platform')->primary();
            $table->boolean('enabled')->default(false);
            $table->boolean('publish_enabled')->default(true);
            $table->boolean('inbox_enabled')->default(true);
            $table->boolean('insights_enabled')->default(true);
            // Operational overrides, same shape as the manifest's `ops`.
            $table->jsonb('overrides')->nullable();
            $table->string('api_version')->nullable();
            // not_required | not_submitted | in_review | approved | rejected
            $table->string('review_status')->default('not_submitted');
            $table->text('review_notes')->nullable();
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });

        Schema::create('connector_apps', function (Blueprint $table) {
            // Also part of the webhook URL: /webhooks/platform/{platform}/{app}
            $table->uuid('id')->primary();
            $table->string('platform');
            $table->string('label');
            // production | test
            $table->string('environment')->default('production');
            // The app used for NEW connections.
            $table->boolean('is_active')->default(false);
            // Mastodon: the instance this app was registered on.
            $table->string('instance_host')->nullable();
            // Encrypted JSON of the manifest's admin credential fields.
            $table->text('credentials')->nullable();
            // field => last 4 characters, for display.
            $table->jsonb('credentials_hint')->nullable();
            // ok | failing | unknown
            $table->string('health')->default('unknown');
            $table->timestampTz('last_test_at')->nullable();
            $table->text('last_test_error')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->softDeletes();

            $table->foreign('platform')->references('platform')->on('connectors')->cascadeOnDelete();
        });

        // Exactly one active app per platform; one app per Mastodon instance.
        DB::statement('CREATE UNIQUE INDEX connector_apps_active_unique ON connector_apps (platform) WHERE is_active AND instance_host IS NULL AND deleted_at IS NULL');
        DB::statement('CREATE UNIQUE INDEX connector_apps_instance_unique ON connector_apps (platform, instance_host) WHERE instance_host IS NOT NULL');
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('connector_apps');
        Schema::dropIfExists('connectors');
    }
};
