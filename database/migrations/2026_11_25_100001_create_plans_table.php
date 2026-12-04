<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::create('plans', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->string('key')->unique();
            $table->string('name');
            $table->text('description')->nullable();
            $table->smallInteger('tier')->default(0);
            $table->string('status')->default('active');
            $table->boolean('is_public')->default(false);
            $table->boolean('is_default')->default(false);
            $table->smallInteger('trial_days')->default(0);
            $table->jsonb('entitlements');
            $table->integer('sort')->default(0);
            $table->timestamps();

            $table->index(['status', 'sort']);
        });

        // At most one default plan.
        DB::statement('CREATE UNIQUE INDEX plans_single_default_unique ON plans (is_default) WHERE is_default');

        Schema::create('plan_prices', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('plan_id')->constrained()->cascadeOnDelete();
            $table->char('currency', 3);
            $table->string('interval');
            $table->bigInteger('amount_minor');
            $table->boolean('tax_inclusive')->default(false);
            $table->string('stripe_price_id')->nullable();
            $table->string('status')->default('active');
            $table->timestamps();
        });

        // One active price per plan, currency and interval; archived prices are kept.
        DB::statement("CREATE UNIQUE INDEX plan_prices_active_unique ON plan_prices (plan_id, currency, \"interval\") WHERE status = 'active'");
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('plan_prices');
        Schema::dropIfExists('plans');
    }
};
