<?php

namespace App\Services;

use App\Models\PromoterPayment;
use App\Models\User;
use App\Models\UserPromoter;
use Illuminate\Support\Facades\DB;

/**
 * Issues the activation pin for a promoter request, and answers "has this
 * request been paid for?".
 *
 * Two callers issue pins: the admin's Generate Pin action (after an offline
 * payment was recorded), and a successful online payment (the gateway result
 * issues the pin itself, so the promoter is not left waiting for an admin).
 * Keeping it in one place means both paths leave exactly the same rows.
 */
class PromoterPinService
{
    /**
     * Issue the pin for $promoter and move its user to APPROVED.
     *
     * Idempotent: a request that is no longer PENDING (pin already issued,
     * activated or rejected) is returned untouched, so a gateway return and
     * its server callback arriving together cannot produce two pins.
     *
     * @param int|null $actorId Admin who clicked Generate Pin; null when a
     *                          payment issued it, which is not a person.
     */
    public function generate(UserPromoter $promoter, ?int $actorId = null): UserPromoter
    {
        return DB::transaction(function () use ($promoter, $actorId) {
            $row = UserPromoter::whereKey($promoter->id)->lockForUpdate()->first();

            if (!$row || (int) $row->status !== UserPromoter::PIN_STATUS_PENDING) {
                return $row ?: $promoter;
            }

            $row->pin = strtoupper('PROM' . random_int(1000, 9999));
            $row->status = UserPromoter::PIN_STATUS_APPROVED;
            $row->pin_generated_at = now();
            $row->updated_by = $actorId;
            $row->save();

            $user = User::find($row->user_id);
            if ($user) {
                $user->current_promoter_level = $row->level;
                $user->promoter_status = User::PROMOTER_STATUS_APPROVED;
                $user->save();
            }

            return $row;
        });
    }

    /** True when a successful payment (online or offline) exists for this request. */
    public function isPaid(int $userPromoterId): bool
    {
        return PromoterPayment::where('user_promoter_id', $userPromoterId)
            ->where('status', PromoterPayment::STATUS_SUCCESS)
            ->where('is_deleted', 0)
            ->exists();
    }

    /** The payment that paid for this request (newest), or null. */
    public function paidPayment(int $userPromoterId): ?PromoterPayment
    {
        return PromoterPayment::where('user_promoter_id', $userPromoterId)
            ->where('status', PromoterPayment::STATUS_SUCCESS)
            ->where('is_deleted', 0)
            ->orderByDesc('id')
            ->first();
    }

    /**
     * True while a payment may still land on this request: paid, or an
     * online attempt started in the last $hours that has no result yet.
     * Requests in this state must not be auto-rejected or rejected by hand —
     * that would take a promoter's money and give them nothing.
     */
    public function hasMoneyInFlight(int $userPromoterId, int $hours = 24): bool
    {
        return PromoterPayment::where('user_promoter_id', $userPromoterId)
            ->where('is_deleted', 0)
            ->where(function ($q) use ($hours) {
                $q->where('status', PromoterPayment::STATUS_SUCCESS)
                  ->orWhere(function ($q) use ($hours) {
                      $q->where('status', PromoterPayment::STATUS_INITIATED)
                        ->where('created_at', '>=', now()->subHours($hours));
                  });
            })
            ->exists();
    }
}
