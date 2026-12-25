<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Partners — external stores, and Starpoint itself (mode `auto`,
     * link_code `starpoint`), that pay StarUpWorld a commission on what SUW
     * members buy from them.
     *
     * Money: wallet_balance is a prepaid balance the admin recharges. It is
     * NEVER written directly by any endpoint — only PartnerWallet changes it,
     * inside a transaction holding this row FOR UPDATE, and every change has
     * an immutable partner_wallet_transactions row whose balance_after equals
     * the new value.
     *
     * The partner logs into its own portal with username + password; the
     * current token's jti is kept in remember_token (single session), the
     * same mechanism the users table uses.
     *
     * partner_code is derived from the id (PTR0001) and never reused, so it
     * carries a plain unique index. link_code is unique among non-NULL values
     * and is cleared when a partner is soft-deleted, so it can be reassigned.
     * username uniqueness among live partners is enforced by UniqueActive.
     */
    public function up(): void
    {
        Schema::create('partners', function (Blueprint $table) {
            $table->id();
            $table->string('partner_code', 20)->nullable()->unique();
            $table->string('company_name', 190);
            $table->string('contact_person', 150)->nullable();
            $table->string('mobile', 15)->nullable();
            $table->string('email', 190)->nullable();
            $table->string('address_line1', 255)->nullable();
            $table->string('address_line2', 255)->nullable();
            $table->string('city', 100)->nullable();
            $table->string('state', 100)->nullable();
            $table->string('pincode', 10)->nullable();
            $table->string('gstin', 15)->nullable();
            $table->string('logo', 255)->nullable();
            $table->decimal('commission_pct', 5, 2)->default(0);
            $table->string('mode', 10)->default('manual');
            $table->string('link_code', 50)->nullable()->unique();
            $table->string('username', 100);
            $table->string('password', 255);
            $table->string('remember_token', 100)->nullable();
            $table->decimal('wallet_balance', 14, 2)->default(0);
            $table->tinyInteger('is_active')->default(1);
            $table->tinyInteger('is_deleted')->default(0);
            $table->unsignedBigInteger('created_by')->nullable();
            $table->unsignedBigInteger('updated_by')->nullable();
            $table->timestamps();

            $table->index(['username', 'is_deleted'], 'partners_username_live_idx');
            $table->index(['is_deleted', 'is_active'], 'partners_live_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('partners');
    }
};
