<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * How the promoter chose to pay for this product pack: ONLINE (UPI / card
     * / net banking through the gateway) or CASH (the full amount at the
     * office, confirmed by an admin). NULL = not chosen yet, which behaves as
     * ONLINE. One mode per request — no splitting.
     */
    public function up(): void
    {
        Schema::table('user_promoters', function (Blueprint $table) {
            $table->string('payment_choice', 10)->nullable()->after('status');
            $table->dateTime('payment_choice_at')->nullable()->after('payment_choice');
        });
    }

    public function down(): void
    {
        Schema::table('user_promoters', function (Blueprint $table) {
            $table->dropColumn(['payment_choice', 'payment_choice_at']);
        });
    }
};
