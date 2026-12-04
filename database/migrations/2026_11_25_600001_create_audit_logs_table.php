<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     *
     * Who did what, to what, from where. Append-only: rows are never updated
     * or deleted by the app. See docs/DATA-MODEL.md (`audit_logs`); the
     * workspace column is `team_id` here because the code calls it a team.
     *
     * No foreign keys on purpose: an entry must outlive the user, workspace
     * or record it is about.
     */
    public function up(): void
    {
        Schema::create('audit_logs', function (Blueprint $table) {
            $table->uuid('id')->primary();
            // null = a platform-level action.
            $table->unsignedBigInteger('team_id')->nullable();
            // user | admin | system
            $table->string('actor_type', 20);
            $table->unsignedBigInteger('actor_id')->nullable();
            // The admin acting as someone else. Not used until impersonation exists.
            $table->unsignedBigInteger('impersonator_id')->nullable();
            // e.g. "admin.user.suspended", "workspace.member.invited", "auth.login"
            $table->string('action', 100);
            $table->string('subject_type', 50)->nullable();
            $table->string('subject_id', 100)->nullable();
            $table->text('summary')->nullable();
            // What changed. Never holds secret values, only the names of the fields.
            $table->json('changes')->nullable();
            $table->string('ip', 45)->nullable();
            $table->text('user_agent')->nullable();
            $table->string('request_id', 100)->nullable();
            $table->timestamp('created_at')->useCurrent()->index();

            $table->index(['team_id', 'created_at']);
            $table->index(['subject_type', 'subject_id', 'created_at']);
            $table->index(['actor_id', 'created_at']);
            $table->index(['action', 'created_at']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('audit_logs');
    }
};
