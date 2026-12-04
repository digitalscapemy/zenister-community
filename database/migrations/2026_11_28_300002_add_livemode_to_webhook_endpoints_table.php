<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     *
     * An endpoint is live or test, like an API key (docs/API.md section
     * 2.1): events about objects made with a test key go to test endpoints
     * only, everything else to live ones. Every endpoint that exists is live.
     */
    public function up(): void
    {
        Schema::table('webhook_endpoints', function (Blueprint $table) {
            $table->boolean('livemode')->default(true)->after('channel_ids');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('webhook_endpoints', function (Blueprint $table) {
            $table->dropColumn('livemode');
        });
    }
};
