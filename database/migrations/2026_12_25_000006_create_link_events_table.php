<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Idempotency store for the signed link endpoints (/api/v1/link/*).
     *
     * One row per event_id (the Idempotency-Key header). It is written in the
     * SAME database transaction as the business change, so a stored response
     * always matches what was committed. A retryable outcome
     * (insufficient_balance, server error) rolls back with the business
     * change, so the hub's retry is evaluated afresh.
     *
     * A repeat with the same body_hash replays response_body with HTTP 200;
     * a repeat with a different body is a 409 idempotency_conflict.
     */
    public function up(): void
    {
        Schema::create('link_events', function (Blueprint $table) {
            $table->id();
            $table->string('event_id', 64)->unique();
            $table->string('key_id', 20);
            $table->string('event_type', 50)->nullable();
            $table->string('method', 10);
            $table->string('path', 255);
            $table->char('body_hash', 64);
            $table->unsignedSmallInteger('response_status')->nullable();
            $table->longText('response_body')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('link_events');
    }
};
