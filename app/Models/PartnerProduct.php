<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** A product a partner lists in its portal; shown view-only in the SUW app. */
class PartnerProduct extends Model
{
    /** Units a pack can be sold in ("1 kg", "500 g", "6 pcs"). */
    public const UOMS = ['kg', 'g', 'l', 'ml', 'pcs', 'pack', 'box', 'dozen', 'bottle', 'jar', 'bag', 'sachet', 'pair', 'set', 'm', 'cm'];

    public const MAX_IMAGES = 8;

    /** Public-disk folder the product photos are written to. */
    public const IMAGE_DIR = 'uploads/partner-products';

    protected $fillable = [
        'partner_id',
        'name',
        'description',
        'images',
        'mrp',
        'sale_price',
        'uom',
        'quantity',
        'is_active',
        'is_deleted',
    ];

    protected $casts = [
        'images' => 'array',
        'is_active' => 'integer',
        'is_deleted' => 'integer',
    ];

    public function partner()
    {
        return $this->belongsTo(Partner::class, 'partner_id');
    }
}
