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

    /**
     * Withdrawal rules per wallet (user columns for balance, minimum, how often).
     * period "month" = once per calendar month on any date; a number = days
     * after the last request. Rejected requests never count.
     */
    const WITHDRAW_RULES = [
        self::WALLET_TYPE_MAIN => [
            'label' => 'Promotion Wallet', 'min' => 100, 'period' => 'month',
            'earning' => 'quiz_total_earning', 'withdrawn' => 'quiz_total_withdraw',
        ],
        self::WALLET_TYPE_SCRATCH => [
            'label' => 'Scratch Wallet', 'min' => 100, 'period' => 14,
            'earning' => 'scratch_total_earning', 'withdrawn' => 'scratch_total_withdraw',
        ],
        self::WALLET_TYPE_GROW => [
            'label' => 'Grow Wallet', 'min' => 100000, 'period' => 'month',
            'earning' => 'saving_total_earning', 'withdrawn' => 'saving_total_withdraw',
        ],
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
