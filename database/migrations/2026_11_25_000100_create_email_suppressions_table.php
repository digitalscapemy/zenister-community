<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::create('email_suppressions', function (Blueprint $table) {
            $table->uuid('id')->primary();
            // Stored lowercased by the model, so a plain unique index is case-insensitive.
            $table->string('email')->unique();
            $table->string('reason'); // hard_bounce | complaint | manual
            $table->string('source'); // sendscape | admin
            $table->json('detail')->nullable();
            $table->timestampTz('created_at')->nullable();
            $table->timestampTz('expires_at')->nullable();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('email_suppressions');
    }
};
