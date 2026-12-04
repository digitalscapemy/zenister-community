<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * The starter kit had three roles: owner, admin and member.
     * Zenister has five: owner, admin, editor, contributor and viewer.
     * "member" was the everyday working role, so it becomes "editor".
     */
    public function up(): void
    {
        DB::table('team_members')->where('role', 'member')->update(['role' => 'editor']);
        DB::table('team_invitations')->where('role', 'member')->update(['role' => 'editor']);

        // Personal workspaces were named "<name>'s Team" by the starter kit.
        DB::table('teams')
            ->where('is_personal', true)
            ->where('name', 'like', "%'s Team")
            ->orderBy('id')
            ->each(function (object $team): void {
                DB::table('teams')->where('id', $team->id)->update([
                    'name' => substr($team->name, 0, -strlen('Team')).'Workspace',
                ]);
            });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        DB::table('team_members')->whereIn('role', ['editor', 'contributor', 'viewer'])->update(['role' => 'member']);
        DB::table('team_invitations')->whereIn('role', ['editor', 'contributor', 'viewer'])->update(['role' => 'member']);
    }
};
