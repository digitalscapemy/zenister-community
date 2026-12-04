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
        Schema::create('coupons', function (Blueprint $table) {
            $table->uuid('id')->primary();
            // Stored upper case, so the unique index is case-insensitive.
            $table->string('code', 64)->unique();
            $table->string('name');
            // Exactly one of the two: a percentage, or a fixed amount in one currency.
            $table->decimal('percent_off', 5, 2)->nullable();
            $table->bigInteger('amount_off_minor')->nullable();
            $table->char('currency', 3)->nullable();
            // once | repeating | forever
            $table->string('duration')->default('once');
            $table->smallInteger('duration_months')->nullable();
            $table->integer('max_redemptions')->nullable();
            $table->integer('times_redeemed')->default(0);
            // Null: every plan. Otherwise a list of plan ids.
            $table->jsonb('plan_ids')->nullable();
            $table->timestampTz('starts_at')->nullable();
            $table->timestampTz('expires_at')->nullable();
            $table->string('status')->default('active');
            $table->timestamps();
        });

        Schema::create('coupon_redemptions', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('coupon_id')->constrained()->cascadeOnDelete();
            $table->foreignId('team_id')->constrained()->cascadeOnDelete();
            $table->uuid('subscription_id')->nullable();
            $table->timestampTz('redeemed_at');
            $table->timestamps();

            // A workspace uses a coupon once.
            $table->unique(['coupon_id', 'team_id']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('coupon_redemptions');
        Schema::dropIfExists('coupons');
    }
};
