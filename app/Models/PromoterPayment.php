<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * One attempt to pay for a promoter plan (the product pack for the level the
 * promoter is upgrading to). Online attempts go through Omniware; an admin
 * can also record an offline collection. One row per ATTEMPT — the gateway
 * rejects a reused order_id, so a retry is a new row.
 */
class PromoterPayment extends Model
{
    const STATUS_INITIATED = 0;
    const STATUS_SUCCESS = 1;
    const STATUS_FAILED = 2;
    const STATUS_CANCELLED = 3;
    // Money returned to the promoter (before pin activation); the pin is void.
    const STATUS_REFUNDED = 4;

    // Refund mode for an online payment: returned through the gateway (done
    // in the Omniware merchant dashboard), back to the card/UPI/bank it came from.
    const REFUND_MODE_GATEWAY = 'GATEWAY';

    const STATUS_LABELS = [
        self::STATUS_INITIATED => 'pending',
        self::STATUS_SUCCESS   => 'success',
        self::STATUS_FAILED    => 'failed',
        self::STATUS_CANCELLED => 'cancelled',
        self::STATUS_REFUNDED  => 'refunded',
    ];

    // Gateway response codes (Appendix 4 of the Omniware integration guide).
    const GATEWAY_CODE_SUCCESS = 0;
    const GATEWAY_CODE_CANCELLED = 1043;
    // Codes that mean "not final yet" — keep the row INITIATED and re-check.
    const GATEWAY_PENDING_CODES = [1006, 1030];

    protected $fillable = [
        'user_id',
        'user_promoter_id',
        'level',
        'order_id',
        'amount',
        'currency',
        'mode',
        'status',
        'gateway_uuid',
        'payment_url',
        'url_expires_at',
        'redirect_to',
        'request_payload',
        'hash_verified',
        'transaction_id',
        'response_code',
        'response_message',
        'error_desc',
        'payment_mode',
        'payment_channel',
        'payment_datetime',
        'settled_via',
        'offline_note',
        'paid_at',
        'gateway_response',
        'refunded_at',
        'refund_mode',
        'refund_reference',
        'refund_note',
        'refunded_by',
        'gateway_refund_id',
        'refund_status',
        'refund_checked_at',
        'is_active',
        'is_deleted',
        'created_by',
        'updated_by',
    ];

    protected $casts = [
        'amount'           => 'decimal:2',
        'gateway_response' => 'array',
        'request_payload'  => 'array',
        'url_expires_at'   => 'datetime',
        'paid_at'          => 'datetime',
        'refunded_at'      => 'datetime',
        'refund_checked_at' => 'datetime',
    ];

    // The raw gateway payload can carry masked card data — keep it off the wire.
    protected $hidden = ['gateway_response', 'payment_url'];

    public function user()
    {
        return $this->belongsTo(User::class);
    }

    public function promoter()
    {
        return $this->belongsTo(UserPromoter::class, 'user_promoter_id');
    }

    public function isFinal(): bool
    {
        return (int) $this->status !== self::STATUS_INITIATED;
    }

    /** Map a gateway response_code to our status. */
    public static function statusFromGatewayCode($code): int
    {
        if ($code === null || $code === '') {
            return self::STATUS_INITIATED;
        }
        $code = (int) $code;
        if ($code === self::GATEWAY_CODE_SUCCESS) {
            return self::STATUS_SUCCESS;
        }
        if ($code === self::GATEWAY_CODE_CANCELLED) {
            return self::STATUS_CANCELLED;
        }
        if (in_array($code, self::GATEWAY_PENDING_CODES, true)) {
            return self::STATUS_INITIATED;
        }
        return self::STATUS_FAILED;
    }

    /** Plan payment reference — "SUWP" + timestamp + random, <= 30 chars. */
    public static function newOrderId(): string
    {
        return 'SUWP' . now()->format('ymdHis') . random_int(1000, 9999);
    }
}
