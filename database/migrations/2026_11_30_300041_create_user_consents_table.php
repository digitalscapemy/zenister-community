<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * What a person agreed to, and when: the privacy notice and the terms at
 * sign-up (PDPA: the record that notice was given and consent obtained).
 * One row per document and version; a new version of a document adds a row.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('user_consents', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            // 'privacy' or 'terms'.
            $table->string('document', 32);
            // The "last updated" date of the document that was shown (config site.legal.updated).
            $table->string('version', 32);
            // Where it was given: 'register' (the checkbox), or 'google' / 'github'
            // (continuing with a provider under the notice next to the buttons).
            $table->string('source', 32);
            // True for a ticked checkbox; false for consent by continuing.
            $table->boolean('explicit');
            $table->string('ip', 45)->nullable();
            $table->string('user_agent', 500)->nullable();
            $table->timestamp('accepted_at');

            $table->unique(['user_id', 'document', 'version']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('user_consents');
    }
};
