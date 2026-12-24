<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Refunds issued through the Omniware Refund API (guide §7):
     *   gateway_refund_id  Omniware's refund_id for this payment's refund
     *   refund_status      Omniware's refund_status text, e.g. "Customer
     *                      Refunded"; 'initiated' until first checked; NULL
     *                      for refunds recorded by hand (cash / dashboard)
     *   refund_checked_at  last Refund Status API check
     * The merchant_refund_id we send is "{order_id}R", so a retried request
     * returns the first refund instead of refunding twice.
     */
    public function up(): void
    {
        Schema::table('promoter_payments', function (Blueprint $table) {
            $table->string('gateway_refund_id', 30)->nullable()->after('refund_note');
            $table->string('refund_status', 40)->nullable()->after('gateway_refund_id');
            $table->dateTime('refund_checked_at')->nullable()->after('refund_status');
        });
    }

    public function down(): void
    {
        Schema::table('promoter_payments', function (Blueprint $table) {
            $table->dropColumn(['gateway_refund_id', 'refund_status', 'refund_checked_at']);
        });
    }
};
