<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Products a partner lists in its portal. The SUW app shows them view
     * only — nothing is bought through SUW.
     *
     * images is a JSON array of paths on the public disk
     * (uploads/partner-products/{uuid}.{ext}). UOM + quantity describe the
     * pack ("1 kg", "500 g"). sale_price <= mrp is enforced by the controller.
     */
    public function up(): void
    {
        Schema::create('partner_products', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('partner_id');
            $table->string('name', 190);
            $table->text('description')->nullable();
            $table->json('images')->nullable();
            $table->decimal('mrp', 12, 2);
            $table->decimal('sale_price', 12, 2);
            $table->string('uom', 20);
            $table->decimal('quantity', 12, 3);
            $table->tinyInteger('is_active')->default(1);
            $table->tinyInteger('is_deleted')->default(0);
            $table->timestamps();

            $table->foreign('partner_id')->references('id')->on('partners');
            $table->index(['partner_id', 'is_deleted', 'is_active'], 'partner_products_partner_live_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('partner_products');
    }
};
