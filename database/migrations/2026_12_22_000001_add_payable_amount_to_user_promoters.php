<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * The pack price this request has to be paid in full, fixed when its
     * first payment starts. Online payments may come in parts (2k + 1k + 2k);
     * locking the target means a Product Prices change half-way through does
     * not move it. NULL = no payment yet; the current price applies.
     */
    public function up(): void
    {
        Schema::table('user_promoters', function (Blueprint $table) {
            $table->decimal('payable_amount', 12, 2)->nullable()->after('payment_choice_at');
        });
    }

    public function down(): void
    {
        Schema::table('user_promoters', function (Blueprint $table) {
            $table->dropColumn('payable_amount');
        });
    }
};
