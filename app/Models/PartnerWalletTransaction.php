<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * One immutable line of a partner's wallet ledger. Inserted by
 * App\Services\PartnerWallet only; updating or deleting a row throws.
 */
class PartnerWalletTransaction extends Model
{
    public const TYPE_RECHARGE = 'recharge';
    public const TYPE_COMMISSION_DEBIT = 'commission_debit';
    public const TYPE_COMMISSION_REVERSAL = 'commission_reversal';
    public const TYPE_ADJUSTMENT = 'adjustment';
    public const TYPE_WITHDRAWAL = 'withdrawal';

    public const TYPES = [
        self::TYPE_RECHARGE,
        self::TYPE_COMMISSION_DEBIT,
        self::TYPE_COMMISSION_REVERSAL,
        self::TYPE_ADJUSTMENT,
        self::TYPE_WITHDRAWAL,
    ];

    public const DIRECTION_CREDIT = 'credit';
    public const DIRECTION_DEBIT = 'debit';

    public const ACTOR_ADMIN = 'admin';
    public const ACTOR_PARTNER = 'partner';
    public const ACTOR_SYSTEM = 'system';

    protected static function booted(): void
    {
        static::updating(function () {
            throw new \LogicException('Partner wallet transactions are immutable.');
        });
        static::deleting(function () {
            throw new \LogicException('Partner wallet transactions are immutable.');
        });
    }

    public function partner()
    {
        return $this->belongsTo(Partner::class, 'partner_id');
    }

    public function purchase()
    {
        return $this->belongsTo(ContinuityPurchase::class, 'continuity_purchase_id');
    }

    public function user()
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    public function creator()
    {
        return $this->belongsTo(User::class, 'created_by');
    }
}
