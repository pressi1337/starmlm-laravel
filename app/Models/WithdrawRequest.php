<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class WithdrawRequest extends Model
{
    //
    const STATUS_PENDING = 0;
    const STATUS_PROCESSING = 1;
    const STATUS_COMPLETED = 2;
    const STATUS_REJECTED = 3;
    const WALLET_TYPE_MAIN = 1;
    const WALLET_TYPE_SCRATCH = 2;
    const WALLET_TYPE_GROW = 3;

    /** Wallet names, the same as the app shows them. */
    const WALLET_TYPE_LABELS = [
        self::WALLET_TYPE_MAIN    => 'Promotion Wallet',
        self::WALLET_TYPE_SCRATCH => 'Scratch Wallet',
        self::WALLET_TYPE_GROW    => 'Grow Wallet',
    ];

    public static function walletTypeLabel($type): string
    {
        return self::WALLET_TYPE_LABELS[(int) $type] ?? 'Unknown';
    }

    public function user()
    {
        return $this->belongsTo(User::class);
    }
    public function bankDetail()
    {
        return $this->hasOne(UserBankDetail::class, 'user_id', 'user_id');
    }
}
