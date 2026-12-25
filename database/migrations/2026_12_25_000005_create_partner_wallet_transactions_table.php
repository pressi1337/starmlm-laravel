<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * The partner wallet ledger. Immutable: rows are inserted, never updated
     * or deleted (the model refuses both), and there is no is_deleted flag.
     *
     *   type       recharge | commission_debit | commission_reversal | adjustment
     *   direction  credit (adds to the wallet) | debit (takes from it)
     *   amount     always > 0; the sign is the direction
     *   balance_after  the wallet balance right after this row — written in
     *              the same transaction, with the partner row FOR UPDATE, so
     *              the ledger replays to partners.wallet_balance exactly.
     *
     * external_ref carries the Starpoint return_number on a reversal; the
     * unique (partner_id, external_ref) index makes a reversal idempotent per
     * return. NULL for everything else.
     */
    public function up(): void
    {
        Schema::create('partner_wallet_transactions', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('partner_id');
            $table->string('type', 25);
            $table->string('direction', 6);
            $table->decimal('amount', 14, 2);
            $table->decimal('balance_after', 14, 2);
            $table->unsignedBigInteger('continuity_purchase_id')->nullable();
            $table->unsignedBigInteger('user_id')->nullable();
            $table->string('reference', 100)->nullable();
            $table->string('external_ref', 50)->nullable();
            $table->string('remarks', 500)->nullable();
            $table->string('actor_type', 10);
            $table->unsignedBigInteger('created_by')->nullable();
            $table->timestamps();

            $table->foreign('partner_id')->references('id')->on('partners');
            $table->foreign('continuity_purchase_id')->references('id')->on('continuity_purchases');
            $table->unique(['partner_id', 'external_ref'], 'partner_wallet_txn_partner_ext_unique');
            $table->index(['partner_id', 'created_at'], 'partner_wallet_txn_partner_date_idx');
            $table->index(['type', 'created_at'], 'partner_wallet_txn_type_date_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('partner_wallet_transactions');
    }
};
