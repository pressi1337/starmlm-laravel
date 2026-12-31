<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class UserPromoter extends Model
{
    const GIFT_DELIVERY_TYPE_PICKUP = 1;
    const GIFT_DELIVERY_TYPE_DELIVERY = 2;
    const PIN_STATUS_PENDING = 0;
    const PIN_STATUS_APPROVED = 1;
    const PIN_STATUS_ACTIVATED = 2;
    const PIN_STATUS_REJECTED = 3; 
    const PROMOTER_STATUS_CLOSED = 4;

    // How the promoter chose to pay for the pack (payment_choice). NULL = not
    // chosen yet, treated as ONLINE.
    const PAYMENT_CHOICE_ONLINE = 'ONLINE';
    const PAYMENT_CHOICE_CASH = 'CASH';

    protected $fillable = [
        'payment_choice',
        'payment_choice_at',
        'payable_amount',
        'user_id',
        'level',
        'gift_delivery_type',
        'gift_delivery_address',
        'wh_number',
        'pin',
        'status',
        'pin_generated_at',
        'activated_at',
        'created_by',
        'updated_by',
        'is_active',
        'is_deleted',
    ];
    public function user()
    {
        return $this->belongsTo(User::class);
    }
    public function createdBy()
    {
        return $this->belongsTo(User::class, 'created_by');
    }
    public function updatedBy()
    {
        return $this->belongsTo(User::class, 'updated_by');
    }

    /**
     * Safety net that raises Terms & Conditions for any pin request still
     * sitting at PENDING. The request itself now raises the term inline (see
     * UserPromoterController::store), so this only catches rows created before
     * that change, or ones whose inline raise failed. $minutes defaults to 0 —
     * no waiting period.
     * Flips the requesting user's promoter_status from PENDING to SHOW_TERM.
     * Idempotent and safe to call repeatedly (the
     * traffic-driven maintenance middleware and the lazy controller fallback
     * both invoke it).
     *
     * Pass $userId to limit the sweep to a single user (used by the lazy
     * fallback on the user's own pin screen); omit it to sweep everyone (used
     * by the maintenance middleware). Returns the number of terms raised.
     */
    public static function autoRaiseDueTerms(int $minutes = 0, ?int $userId = null): int
    {
        $cutoff = now()->subMinutes($minutes);

        $query = self::where('status', self::PIN_STATUS_PENDING)
            ->where('is_deleted', 0)
            ->where('created_at', '<=', $cutoff)
            ->whereHas('user', function ($q) {
                $q->where('promoter_status', User::PROMOTER_STATUS_PENDING);
            });

        if ($userId !== null) {
            $query->where('user_id', $userId);
        }

        $raised = 0;
        foreach ($query->get() as $promoter) {
            // Re-check inside the loop so a manual raise that lands between the
            // query and here is never overwritten.
            $user = User::find($promoter->user_id);
            if ($user && (int) $user->promoter_status === User::PROMOTER_STATUS_PENDING) {
                $user->promoter_status = User::PROMOTER_STATUS_SHOW_TERM;
                $user->save();
                $raised++;
            }
        }

        return $raised;
    }
}
