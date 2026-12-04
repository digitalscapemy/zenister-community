<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     *
     * Gateway-neutral source of truth for which plan a team is on. Dunning,
     * coupon and pending-downgrade columns arrive with the billing phase.
     */
    public function up(): void
    {
        Schema::create('subscriptions', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignId('team_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('plan_id')->constrained()->restrictOnDelete();
            $table->foreignUuid('plan_price_id')->nullable()->constrained()->restrictOnDelete();
            $table->string('gateway')->default('manual');
            $table->string('gateway_subscription_id')->nullable();
            $table->string('status');
            $table->timestampTz('trial_ends_at')->nullable();
            $table->timestampTz('current_period_start')->nullable();
            $table->timestampTz('current_period_end')->nullable();
            $table->boolean('cancel_at_period_end')->default(false);
            $table->timestampTz('canceled_at')->nullable();
            $table->timestampTz('ended_at')->nullable();
            $table->timestampTz('grace_ends_at')->nullable();
            $table->timestamps();

            $table->index('team_id');
            $table->unique(['gateway', 'gateway_subscription_id']);
        });

        // One live subscription per team.
        DB::statement("CREATE UNIQUE INDEX subscriptions_team_live_unique ON subscriptions (team_id) WHERE status NOT IN ('canceled', 'expired')");
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('subscriptions');
    }
};
