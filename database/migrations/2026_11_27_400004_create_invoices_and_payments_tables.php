<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     *
     * Invoices and payments are kept for tax records even after a workspace
     * is gone, so they do not cascade with the team.
     */
    public function up(): void
    {
        Schema::create('invoices', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignId('team_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignUuid('subscription_id')->nullable()->constrained()->nullOnDelete();
            // Given when the invoice is finalised: ZN-2026-000123.
            $table->string('number')->nullable()->unique();
            // subscription | renewal | proration | manual
            $table->string('kind')->default('subscription');
            $table->string('status')->default('draft');
            $table->char('currency', 3);
            $table->bigInteger('subtotal_minor')->default(0);
            $table->bigInteger('discount_minor')->default(0);
            $table->bigInteger('tax_minor')->default(0);
            $table->bigInteger('total_minor')->default(0);
            $table->decimal('tax_rate', 5, 2)->default(0);
            $table->boolean('tax_inclusive')->default(false);
            $table->jsonb('lines');
            // Seller and buyer details as they were when the invoice was issued.
            $table->jsonb('billing_snapshot')->nullable();
            $table->timestampTz('period_start')->nullable();
            $table->timestampTz('period_end')->nullable();
            $table->string('gateway');
            $table->string('gateway_invoice_id')->nullable();
            $table->text('hosted_url')->nullable();
            $table->uuid('plan_price_id')->nullable();
            $table->uuid('coupon_id')->nullable();
            $table->string('note', 500)->nullable();
            $table->timestampTz('issued_at')->nullable();
            $table->timestampTz('due_at')->nullable();
            $table->timestampTz('paid_at')->nullable();
            $table->timestamps();

            $table->index(['team_id', 'issued_at']);
            $table->unique(['gateway', 'gateway_invoice_id']);
        });

        Schema::create('payments', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignId('team_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignUuid('invoice_id')->nullable()->constrained()->nullOnDelete();
            $table->string('gateway');
            // The idempotency key of everything a gateway tells us about a payment.
            $table->string('gateway_payment_id');
            $table->string('method')->nullable();
            $table->string('status')->default('pending');
            $table->bigInteger('amount_minor');
            $table->bigInteger('refunded_minor')->default(0);
            $table->char('currency', 3);
            $table->string('failure_code')->nullable();
            $table->string('failure_message', 500)->nullable();
            $table->timestampTz('paid_at')->nullable();
            // Other ids the gateway knows this payment by. Never card details.
            $table->jsonb('raw')->nullable();
            $table->timestamps();

            $table->unique(['gateway', 'gateway_payment_id']);
            $table->index(['team_id', 'created_at']);
            $table->index('invoice_id');
            $table->index('status');
        });

        // Invoice numbers: one counter per year, locked while the next number is taken.
        Schema::create('billing_sequences', function (Blueprint $table) {
            $table->string('key')->primary();
            $table->bigInteger('value')->default(0);
            $table->timestamps();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('billing_sequences');
        Schema::dropIfExists('payments');
        Schema::dropIfExists('invoices');
    }
};
