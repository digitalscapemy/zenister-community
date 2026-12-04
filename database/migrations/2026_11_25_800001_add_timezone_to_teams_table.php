<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     *
     * The workspace's IANA timezone (docs/DATA-MODEL.md, `workspaces.timezone`):
     * the timezone posts are scheduled in by default, the Plan calendar's
     * days, and the month a scheduled post counts against.
     */
    public function up(): void
    {
        Schema::table('teams', function (Blueprint $table) {
            $table->string('timezone')->default('UTC');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('teams', function (Blueprint $table) {
            $table->dropColumn('timezone');
        });
    }
};
