<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     *
     * A repeating post can take queue slots: each occurrence goes into the
     * next free slot of every channel on or after its day, instead of out
     * at a fixed time.
     */
    public function up(): void
    {
        Schema::table('post_series', function (Blueprint $table) {
            $table->boolean('uses_queue')->default(false);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('post_series', function (Blueprint $table) {
            $table->dropColumn('uses_queue');
        });
    }
};
