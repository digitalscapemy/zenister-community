<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     *
     * Meters for limits counted over a period (posts per month, API calls per
     * month). Limits counted from what exists right now (channels, members,
     * flows, storage) are read straight from their own tables instead.
     */
    public function up(): void
    {
        Schema::create('usage_counters', function (Blueprint $table) {
            $table->foreignId('team_id')->constrained()->cascadeOnDelete();
            $table->string('metric');
            $table->date('period_start');
            $table->unsignedBigInteger('used')->default(0);
            $table->timestampTz('notified_80_at')->nullable();
            $table->timestampTz('updated_at')->nullable();

            $table->primary(['team_id', 'metric', 'period_start']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('usage_counters');
    }
};
