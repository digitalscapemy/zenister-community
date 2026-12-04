<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     *
     * An address may be both a live and a test endpoint of a workspace:
     * the two receive different events and sign with different secrets.
     */
    public function up(): void
    {
        Schema::table('webhook_endpoints', function (Blueprint $table) {
            $table->dropUnique(['team_id', 'url']);
            $table->unique(['team_id', 'url', 'livemode']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('webhook_endpoints', function (Blueprint $table) {
            $table->dropUnique(['team_id', 'url', 'livemode']);
            $table->unique(['team_id', 'url']);
        });
    }
};
