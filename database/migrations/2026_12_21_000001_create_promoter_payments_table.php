<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Promoter plan payments — the product pack a promoter buys for the level
     * they are upgrading to, paid through Omniware (Federal Bank) or recorded
     * offline by an admin.
     *
     * One row per payment ATTEMPT: the gateway rejects a reused order_id, so a
     * retry after a failure is a new row with a new order_id.
     */
    public function up(): void
    {
        Schema::create('promoter_payments', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('user_id');
            $table->unsignedBigInteger('user_promoter_id');
            $table->tinyInteger('level');
            // Our merchant reference sent to the gateway — varchar(30) there.
            $table->string('order_id', 30)->unique();
            $table->decimal('amount', 12, 2);
            $table->string('currency', 3)->default('INR');
            $table->string('mode', 4)->default('LIVE');
            // 0 initiated, 1 success, 2 failed, 3 cancelled, 4 refunded (PromoterPayment::STATUS_*)
            $table->tinyInteger('status')->default(0);

            // Hosted payment page (two-step integration).
            $table->string('gateway_uuid', 64)->nullable();
            $table->string('payment_url', 500)->nullable();
            $table->dateTime('url_expires_at')->nullable();
            // App origin the browser is sent back to after paying.
            $table->string('redirect_to', 255)->nullable();
            // What we sent to the gateway (without the hash) — for support.
            $table->json('request_payload')->nullable();

            // Result, as reported by the gateway.
            $table->string('transaction_id', 64)->nullable();
            $table->integer('response_code')->nullable();
            $table->string('response_message', 255)->nullable();
            $table->string('error_desc', 500)->nullable();
            $table->string('payment_mode', 100)->nullable();
            $table->string('payment_channel', 100)->nullable();
            $table->string('payment_datetime', 30)->nullable();
            // return | callback | status_api | offline — what settled the row.
            $table->string('settled_via', 20)->nullable();
            // Note typed by the admin who recorded an offline collection.
            $table->string('offline_note', 255)->nullable();
            // 1 = response hash matched, 0 = mismatch, null = not checked (Status API / offline).
            $table->tinyInteger('hash_verified')->nullable();
            $table->dateTime('paid_at')->nullable();
            $table->json('gateway_response')->nullable();

            // Refund — full amount, same mode it was paid in, only before the
            // pin is activated. GATEWAY = refunded from the Omniware dashboard.
            $table->dateTime('refunded_at')->nullable();
            $table->string('refund_mode', 20)->nullable();
            $table->string('refund_reference', 64)->nullable();
            $table->string('refund_note', 255)->nullable();
            $table->unsignedBigInteger('refunded_by')->nullable();

            $table->tinyInteger('is_active')->default(1);
            $table->tinyInteger('is_deleted')->default(0);
            $table->unsignedBigInteger('created_by')->nullable();
            $table->unsignedBigInteger('updated_by')->nullable();
            $table->timestamps();

            $table->index(['user_promoter_id', 'status']);
            $table->index(['user_id', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('promoter_payments');
    }
};
