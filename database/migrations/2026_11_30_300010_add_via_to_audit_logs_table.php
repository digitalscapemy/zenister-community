<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     *
     * Audit entries now tell an API key, a connected app (MCP client) and a
     * flow apart from the member behind them: `actor_type` gains `api_key`,
     * `mcp_client` and `flow`, and these two columns name which one acted.
     * `actor_id` stays the member it acts as. Existing rows keep null.
     */
    public function up(): void
    {
        Schema::table('audit_logs', function (Blueprint $table) {
            // The API key, the OAuth client or the flow (all UUIDs). No foreign key: an entry outlives it.
            $table->string('via_id', 64)->nullable()->after('actor_id');
            // Its name when it acted, so the entry still reads after it is revoked or deleted.
            $table->string('via_name', 255)->nullable()->after('via_id');

            $table->index(['via_id', 'created_at']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('audit_logs', function (Blueprint $table) {
            $table->dropIndex(['via_id', 'created_at']);
            $table->dropColumn(['via_id', 'via_name']);
        });
    }
};
