<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     *
     * The per-channel publish lock (App\Actions\Engine\ChannelPublishLock):
     * one worker at a time talks to a platform for a channel. The lock is a
     * lease: a token and the moment it runs out, so a worker that died
     * never blocks the channel for longer than that.
     */
    public function up(): void
    {
        Schema::table('channels', function (Blueprint $table) {
            $table->string('publish_lock_token', 64)->nullable();
            $table->timestampTz('publish_lock_expires_at')->nullable();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('channels', function (Blueprint $table) {
            $table->dropColumn(['publish_lock_token', 'publish_lock_expires_at']);
        });
    }
};
