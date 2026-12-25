<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Continuity purchases — an SUW member buying from a partner.
     *
     *   source 'app'       : the member raised it in the SUW app with bill
     *                        photos; the partner approves (commission is
     *                        debited) or rejects it. Pending -> decided ONCE.
     *   source 'starpoint' : created by the link hub for a delivered Starpoint
     *                        order; recorded already approved, decided_by
     *                        'system', external_ref = Starpoint order_number.
     *
     * commission_pct / commission_amount are frozen at approval, so a later
     * change to the partner's percentage never rewrites history.
     * commission_reversed is the running total of reversals (returns) and can
     * never exceed commission_amount.
     *
     * (partner_id, external_ref) is unique: one order is recorded once.
     * MySQL allows many NULL external_ref rows, which is every app purchase.
     */
    public function up(): void
    {
        Schema::create('continuity_purchases', function (Blueprint $table) {
            $table->id();
            $table->string('purchase_ref', 20)->nullable()->unique();
            $table->unsignedBigInteger('partner_id');
            $table->unsignedBigInteger('user_id');
            $table->decimal('amount', 14, 2);
            $table->date('purchase_date');
            $table->json('bill_images')->nullable();
            $table->string('remarks', 500)->nullable();
            $table->string('source', 20)->default('app');
            $table->string('external_ref', 50)->nullable();
            $table->string('invoice_number', 50)->nullable();
            $table->json('meta')->nullable();
            $table->tinyInteger('status')->default(0);
            $table->decimal('commission_pct', 5, 2)->nullable();
            $table->decimal('commission_amount', 14, 2)->nullable();
            $table->decimal('commission_reversed', 14, 2)->default(0);
            $table->string('decided_by', 20)->nullable();
            $table->dateTime('decided_at')->nullable();
            $table->string('rejection_reason', 500)->nullable();
            $table->tinyInteger('is_active')->default(1);
            $table->tinyInteger('is_deleted')->default(0);
            $table->unsignedBigInteger('created_by')->nullable();
            $table->unsignedBigInteger('updated_by')->nullable();
            $table->timestamps();

            $table->foreign('partner_id')->references('id')->on('partners');
            $table->unique(['partner_id', 'external_ref'], 'continuity_purchases_partner_ext_unique');
            $table->index(['partner_id', 'status', 'purchase_date'], 'continuity_purchases_partner_status_idx');
            $table->index(['user_id', 'purchase_date'], 'continuity_purchases_user_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('continuity_purchases');
    }
};
