<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * A person's requests for a copy of their data (PDPA: right of access).
     * The archive is a file on a private disk; it and this row are removed
     * by `retention:prune` once `expires_at` has passed.
     */
    public function up(): void
    {
        Schema::create('data_exports', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            // pending | ready | failed | expired
            $table->string('status')->default('pending');
            $table->string('disk')->default('local');
            // Null until the archive is written, and again once it is removed.
            $table->string('path')->nullable();
            $table->unsignedBigInteger('size_bytes')->nullable();
            $table->text('error')->nullable();
            $table->timestampTz('ready_at')->nullable();
            // After this the archive can no longer be downloaded.
            $table->timestampTz('expires_at')->nullable();
            $table->timestampTz('downloaded_at')->nullable();
            $table->timestamps();

            $table->index(['user_id', 'created_at']);
            $table->index(['status', 'expires_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('data_exports');
    }
};
