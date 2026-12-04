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
        // Every trip to a gateway's hosted page: what it was for, and how it ended.
        Schema::create('billing_checkouts', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignId('team_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->string('gateway');
            // subscribe | change | invoice | payment_method
            $table->string('kind');
            // pending | completed | failed | canceled | expired
            $table->string('status')->default('pending');
            $table->uuid('plan_price_id')->nullable();
            $table->uuid('coupon_id')->nullable();
            $table->uuid('invoice_id')->nullable();
            // Stripe: the Checkout Session id. CHIP: the purchase id.
            $table->string('gateway_reference')->nullable();
            $table->bigInteger('amount_minor')->default(0);
            $table->char('currency', 3);
            $table->timestampTz('completed_at')->nullable();
            $table->timestamps();

            $table->unique(['gateway', 'gateway_reference']);
            $table->index(['team_id', 'status']);
        });

        // Every event a gateway sent: stored first, processed once.
        Schema::create('billing_events', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->string('gateway');
            $table->string('event_id');
            $table->string('type');
            $table->string('kind');
            // received | processed | ignored | failed
            $table->string('status')->default('received');
            $table->smallInteger('attempts')->default(0);
            $table->string('error', 1000)->nullable();
            $table->jsonb('payload');
            $table->timestampTz('occurred_at')->nullable();
            $table->timestampTz('processed_at')->nullable();
            $table->timestamps();

            $table->unique(['gateway', 'event_id']);
            $table->index(['status', 'created_at']);
        });

        // Things Zenister created at a gateway to mirror its own records:
        // Stripe prices, coupons and tax rates. Kept per mode, because test
        // and live ids are different objects.
        Schema::create('billing_gateway_refs', function (Blueprint $table) {
            $table->id();
            $table->string('gateway');
            $table->string('mode');
            $table->string('kind');
            $table->string('local_key');
            $table->string('remote_id');
            $table->timestamps();

            $table->unique(['gateway', 'mode', 'kind', 'local_key']);
            $table->index(['gateway', 'mode', 'kind', 'remote_id']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('billing_gateway_refs');
        Schema::dropIfExists('billing_events');
        Schema::dropIfExists('billing_checkouts');
    }
};
