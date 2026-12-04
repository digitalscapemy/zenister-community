<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     *
     * Outbound webhooks. See docs/API.md sections 4.14 and 5 and
     * docs/DATA-MODEL.md section 3.9. An endpoint is a customer's URL and
     * the events it wants; a delivery is one event for one endpoint, and
     * its `next_attempt_at` is where the retry schedule lives. Nothing is
     * kept only in the queue.
     */
    public function up(): void
    {
        Schema::create('webhook_endpoints', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignId('team_id')->constrained()->cascadeOnDelete();
            // https only; checked by SafeHttp when saved and again on every send.
            $table->string('url', 1000);
            $table->string('description')->nullable();
            // `whsec_...`, encrypted. It must be readable again to sign with.
            $table->text('secret');
            // The secret before the last rotation: still signed with for 24 hours.
            $table->text('previous_secret')->nullable();
            $table->timestampTz('previous_secret_expires_at')->nullable();
            // Event names of docs/API.md section 5.2, or ["*"].
            $table->json('events');
            // Only events about these channels. Null = every channel.
            $table->json('channel_ids')->nullable();
            // enabled | paused (by a member) | disabled (by the system)
            $table->string('status')->default('enabled');
            // consecutive_failures | gone
            $table->string('disabled_reason')->nullable();
            // Failed attempts since the last success.
            $table->unsignedInteger('consecutive_failures')->default(0);
            // The first failure after the last success: what "no success for 5 days" is measured from.
            $table->timestampTz('failing_since')->nullable();
            // When the owners were warned about the current run of failures.
            $table->timestampTz('warned_at')->nullable();
            $table->timestampTz('last_success_at')->nullable();
            $table->timestampTz('last_failure_at')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->unique(['team_id', 'url']);
            $table->index(['team_id', 'status']);
        });

        Schema::create('webhook_deliveries', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignId('team_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('webhook_endpoint_id')->constrained('webhook_endpoints')->cascadeOnDelete();
            // `evt_...`: the `webhook-id` header. The same for every endpoint, retry and resend of one event.
            $table->string('event_id');
            $table->string('event_type');
            // The envelope exactly as it is sent, byte for byte.
            $table->longText('payload');
            // event | test | redelivery
            $table->string('trigger')->default('event');
            // pending | succeeded | failed | exhausted
            $table->string('status')->default('pending');
            $table->unsignedSmallInteger('attempts')->default(0);
            // When the next attempt is due. Null once the delivery is over.
            $table->timestampTz('next_attempt_at')->nullable();
            // Set while a worker is sending, so two workers never send the same attempt.
            $table->timestampTz('lease_expires_at')->nullable();
            $table->unsignedSmallInteger('response_status')->nullable();
            // The first kilobyte of what the endpoint answered.
            $table->text('response_excerpt')->nullable();
            // timeout | connection_failed | tls_error | dns_error | blocked_address | endpoint_paused | endpoint_disabled
            $table->string('error')->nullable();
            $table->unsignedInteger('duration_ms')->nullable();
            $table->timestampTz('last_attempt_at')->nullable();
            $table->timestampTz('completed_at')->nullable();
            $table->timestamps();

            $table->index(['webhook_endpoint_id', 'created_at']);
            $table->index(['status', 'next_attempt_at']);
            $table->index(['team_id', 'event_id']);
            $table->index('created_at');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('webhook_deliveries');
        Schema::dropIfExists('webhook_endpoints');
    }
};
