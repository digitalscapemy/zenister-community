<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     *
     * The billing half of a subscription: dunning, a downgrade waiting for
     * the period end, the coupon in use. The two id columns carry no
     * database constraint because SQLite cannot add one to an existing
     * table; the models keep them in step.
     */
    public function up(): void
    {
        Schema::table('subscriptions', function (Blueprint $table) {
            $table->smallInteger('dunning_step')->default(0);
            $table->timestampTz('past_due_since')->nullable();
            $table->timestampTz('next_dunning_at')->nullable();
            $table->uuid('pending_plan_price_id')->nullable();
            $table->uuid('coupon_id')->nullable();
            $table->timestampTz('coupon_ends_at')->nullable();
            $table->string('cancel_reason', 500)->nullable();
            $table->timestampTz('trial_reminded_at')->nullable();
            // When the gateway last told us about this subscription; older news is ignored.
            $table->timestampTz('gateway_synced_at')->nullable();
            $table->jsonb('meta')->nullable();

            $table->index('next_dunning_at');
            $table->index(['gateway', 'current_period_end']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('subscriptions', function (Blueprint $table) {
            $table->dropIndex(['next_dunning_at']);
            $table->dropIndex(['gateway', 'current_period_end']);
        });

        Schema::table('subscriptions', function (Blueprint $table) {
            $table->dropColumn([
                'dunning_step', 'past_due_since', 'next_dunning_at', 'pending_plan_price_id', 'coupon_id',
                'coupon_ends_at', 'cancel_reason', 'trial_reminded_at', 'gateway_synced_at', 'meta',
            ]);
        });
    }
};
