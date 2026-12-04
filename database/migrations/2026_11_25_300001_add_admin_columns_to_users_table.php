<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     *
     * Columns from docs/DATA-MODEL.md (`users`): who may open /admin, and
     * whether the account is allowed to sign in at all.
     */
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            // superadmin | support; null = not an admin.
            $table->string('admin_role')->nullable()->index();
            // active | suspended
            $table->string('status')->default('active');
            $table->text('status_reason')->nullable();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropIndex(['admin_role']);
            $table->dropColumn(['admin_role', 'status', 'status_reason']);
        });
    }
};
