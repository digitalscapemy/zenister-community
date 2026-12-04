<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     *
     * Billing details of a workspace and its identity at each gateway.
     * One row per workspace, created the first time billing is opened.
     */
    public function up(): void
    {
        Schema::create('billing_customers', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignId('team_id')->unique()->constrained()->cascadeOnDelete();
            $table->string('legal_name')->nullable();
            $table->string('email')->nullable();
            $table->string('address_line1')->nullable();
            $table->string('address_line2')->nullable();
            $table->string('city')->nullable();
            $table->string('state')->nullable();
            $table->string('postcode', 20)->nullable();
            $table->char('country', 2)->nullable();
            $table->string('tax_id')->nullable();
            $table->string('stripe_id')->nullable()->unique();
            $table->string('chip_client_id')->nullable();
            // Encrypted: the CHIP recurring token a saved card is charged with.
            $table->text('chip_token')->nullable();
            $table->string('pm_gateway')->nullable();
            $table->string('pm_type')->nullable();
            $table->string('pm_brand')->nullable();
            $table->string('pm_last_four', 4)->nullable();
            $table->string('pm_expires', 7)->nullable();
            // A workspace gets one trial, ever.
            $table->timestampTz('trial_used_at')->nullable();
            $table->timestamps();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('billing_customers');
    }
};
