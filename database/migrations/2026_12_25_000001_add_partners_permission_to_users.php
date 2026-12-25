<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Eleventh sub-admin permission: Partners.
     *
     * Grants full access to the Partners surface — the partner master, wallet
     * recharges, the cross-partner transaction ledger and every continuity
     * purchase. Worth being clear: a recharge puts money on a partner wallet,
     * so a sub-admin with this flag moves money, exactly as a super-admin can.
     *
     * Default 0 like every other can_* flag; nobody gains access by this
     * migration alone.
     */
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->boolean('can_partners')->default(false)->after('can_withdraw_requests');
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn('can_partners');
        });
    }
};
