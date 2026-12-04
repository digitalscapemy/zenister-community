<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     *
     * System settings and integration keys, edited from /admin. Every value
     * is encrypted with APP_KEY. See docs/DATA-MODEL.md (`system_settings`).
     */
    public function up(): void
    {
        Schema::create('system_settings', function (Blueprint $table) {
            // e.g. "auth.google.client_secret"
            $table->string('key')->primary();
            // e.g. "auth.google"
            $table->string('group')->index();
            // Encrypted JSON of the value.
            $table->text('value');
            // false = may be shown again in the admin (e.g. a client ID).
            $table->boolean('is_secret')->default(false);
            // Last 4 characters of a secret, for display.
            $table->string('hint')->nullable();
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('system_settings');
    }
};
