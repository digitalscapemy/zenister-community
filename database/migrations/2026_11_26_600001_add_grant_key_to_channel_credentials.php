<?php

use App\Connectors\Runtime\ChannelContexts;
use App\Connectors\Runtime\TokenSet;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     *
     * Channels connected from one sign-in can hold the very same tokens
     * (several LinkedIn Pages, Tumblr blogs, Google locations). `grant_key`
     * is a keyed fingerprint of those tokens, so the copies can be found,
     * locked and refreshed together: refreshing one alone would leave the
     * others with a refresh token the platform has already replaced.
     */
    public function up(): void
    {
        Schema::table('channel_credentials', function (Blueprint $table) {
            // HMAC-SHA256 of the refresh token (else the access token) with APP_KEY. Not a secret, not reversible.
            $table->string('grant_key', 64)->nullable();
            $table->index('grant_key');
        });

        // Credentials saved before this column existed.
        DB::table('channel_credentials')
            ->join('channels', 'channels.id', '=', 'channel_credentials.channel_id')
            ->orderBy('channel_credentials.channel_id')
            ->select(['channel_credentials.channel_id', 'channel_credentials.access_token', 'channel_credentials.refresh_token', 'channels.platform'])
            ->each(function (object $row): void {
                try {
                    $tokens = new TokenSet(
                        accessToken: $row->access_token === null ? null : Crypt::decryptString($row->access_token),
                        refreshToken: $row->refresh_token === null ? null : Crypt::decryptString($row->refresh_token),
                    );
                } catch (Throwable) {
                    // Unreadable with this APP_KEY: it stays on its own.
                    return;
                }

                DB::table('channel_credentials')
                    ->where('channel_id', $row->channel_id)
                    ->update(['grant_key' => ChannelContexts::grantKey($row->platform, $tokens)]);
            });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('channel_credentials', function (Blueprint $table) {
            $table->dropIndex(['grant_key']);
            $table->dropColumn('grant_key');
        });
    }
};
