<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * `team_invitations.code` held the token of the emailed link as it was sent.
 * From now on it holds the token's SHA-256 (App\Models\TeamInvitation).
 *
 * Existing rows are hashed in place, so links that are already in people's
 * mailboxes keep working: the app hashes the token it is given and looks
 * that up. A row that already looks like a hash (64 lowercase hex characters;
 * the old tokens are 64 mixed-case letters and digits) is left alone, which
 * makes running this twice harmless.
 *
 * There is no way back: the tokens cannot be recovered from their hashes.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::table('team_invitations')
            ->select(['id', 'code'])
            ->orderBy('id')
            ->chunkById(500, function ($invitations): void {
                foreach ($invitations as $invitation) {
                    if (preg_match('/\A[0-9a-f]{64}\z/', (string) $invitation->code) === 1) {
                        continue;
                    }

                    DB::table('team_invitations')
                        ->where('id', $invitation->id)
                        ->update(['code' => hash('sha256', (string) $invitation->code)]);
                }
            });
    }

    public function down(): void
    {
        // Irreversible on purpose. Pending invitations stay valid either way.
    }
};
