<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Total pack price per promoter level: the exact amount a promoter pays
     * for the product pack (online or cash).
     *
     * The admin types it in rather than it being worked out from the sales
     * price x boxes, so the amount collected is a round figure the business
     * chose and never drifts by paise from rounding. Invoices are untouched:
     * they still bill from price (sales price per box) x quantity.
     */
    public function up(): void
    {
        Schema::table('product_prices', function (Blueprint $table) {
            $table->decimal('pack_price', 12, 2)->nullable()->after('mrp');
        });
    }

    public function down(): void
    {
        Schema::table('product_prices', function (Blueprint $table) {
            $table->dropColumn('pack_price');
        });
    }
};
