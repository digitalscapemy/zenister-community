<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     *
     * Where each person is in the guided start on Plan, and whether the
     * welcome email went out. One row per user, made the first time it is
     * needed; a user without a row has not started.
     */
    public function up(): void
    {
        Schema::create('user_onboardings', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->unique()->constrained()->cascadeOnDelete();
            // App\Onboarding\OnboardingStep: the step to show next.
            $table->string('step')->default('workspace');
            // Set when the guide was finished or closed: it is not shown again.
            $table->timestamp('finished_at')->nullable();
            // Set when the welcome email was sent, so it is sent once.
            $table->timestamp('welcomed_at')->nullable();
            $table->timestamps();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('user_onboardings');
    }
};
