<?php

namespace App\Services;

use App\Models\ProductPrice;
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

    /**
     * Refund a paid request — allowed only BEFORE the pin is activated.
     *
     * Always the full amount, in the same mode it was paid: an online payment
     * goes back through the gateway (the admin refunds it in the Omniware
     * dashboard and enters that refund's reference here); cash goes back as
     * cash, a bank transfer as a bank transfer.
     *
     * The request is closed and its pin voided, and the promoter returns to
     * the level they held before this upgrade (or none).
     *
     * @return PromoterPayment|string The refunded payment, or why it was refused.
     */
    public function refund(UserPromoter $promoter, ?string $reference, ?string $note, ?int $actorId): PromoterPayment|string
    {
        return DB::transaction(function () use ($promoter, $reference, $note, $actorId) {
            // Lock the request first: activatePin claims it with a conditional
            // update, so a refund and an activation can never both succeed.
            $row = UserPromoter::whereKey($promoter->id)->lockForUpdate()->first();
            if (!$row || $row->is_deleted) {
                return 'Pin request not found.';
            }

            $status = (int) $row->status;
            if ($status === UserPromoter::PIN_STATUS_ACTIVATED) {
                return 'The pin is already activated. A refund is only possible before activation.';
            }
            if (!in_array($status, [UserPromoter::PIN_STATUS_PENDING, UserPromoter::PIN_STATUS_APPROVED], true)) {
                return 'This request is closed.';
            }

            $payment = PromoterPayment::where('user_promoter_id', $row->id)
                ->where('status', PromoterPayment::STATUS_SUCCESS)
                ->where('is_deleted', 0)
                ->orderByDesc('id')
                ->lockForUpdate()
                ->first();
            if (!$payment) {
                return 'There is no payment on this request to refund.';
            }

            $online = $payment->settled_via !== 'offline';
            $mode = $online ? PromoterPayment::REFUND_MODE_GATEWAY : (string) $payment->payment_mode;
            $reference = trim((string) $reference);
            if ($reference === '' && $mode !== 'CASH') {
                return $online
                    ? 'Enter the refund reference from the Omniware dashboard.'
                    : 'Enter the refund reference (UTR / transaction / cheque number).';
            }

            // A request paid online in parts carries several successes;
            // refunding the request returns every one of them.
            PromoterPayment::where('user_promoter_id', $row->id)
                ->where('status', PromoterPayment::STATUS_SUCCESS)
                ->where('is_deleted', 0)
                ->get()
                ->each(function (PromoterPayment $p) use ($reference, $note, $actorId) {
                    $p->fill([
                        'status'           => PromoterPayment::STATUS_REFUNDED,
                        'refunded_at'      => now(),
                        'refund_mode'      => $p->settled_via !== 'offline'
                            ? PromoterPayment::REFUND_MODE_GATEWAY
                            : (string) $p->payment_mode,
                        'refund_reference' => $reference !== '' ? mb_substr($reference, 0, 64) : null,
                        'refund_note'      => $note !== null && $note !== '' ? mb_substr($note, 0, 255) : null,
                        'refunded_by'      => $actorId,
                        'updated_by'       => $actorId,
                    ])->save();
                });

            // Void the request and its pin.
            $row->status = UserPromoter::PROMOTER_STATUS_CLOSED;
            $row->pin = null;
            $row->updated_by = $actorId;
            $row->save();

            // Back to the level held before this upgrade — the newest
            // activated cycle — or to no level at all.
            $user = User::find($row->user_id);
            if ($user) {
                $previous = UserPromoter::where('user_id', $user->id)
                    ->where('id', '!=', $row->id)
                    ->where('status', UserPromoter::PIN_STATUS_ACTIVATED)
                    ->where('is_deleted', 0)
                    ->orderByDesc('activated_at')
                    ->orderByDesc('id')
                    ->first();
                $user->current_promoter_level = $previous ? $previous->level : null;
                $user->promoter_status = $previous ? User::PROMOTER_STATUS_ACTIVATED : null;
                $user->save();
            }

            return $payment->fresh();
        });
    }

    /**
     * Refund ONE online part of a pack, leaving the rest of the pack alone.
     *
     * Allowed only when it cannot leave a pin without full money behind it:
     *   - the pin is not issued yet (the pack stays open; the balance goes
     *     back up and the promoter can pay again), or
     *   - the pack is overpaid and what remains still covers the amount due
     *     (e.g. a payment that went through twice) — pin and pack unchanged.
     * Anything else is a whole-pack refund (refund()).
     *
     * Cash/offline payments are one full payment and are refunded with the
     * whole pack.
     *
     * @return PromoterPayment|string The refunded part, or why it was refused.
     */
    public function refundPart(UserPromoter $promoter, string $orderId, ?string $reference, ?string $note, ?int $actorId): PromoterPayment|string
    {
        return DB::transaction(function () use ($promoter, $orderId, $reference, $note, $actorId) {
            $row = UserPromoter::whereKey($promoter->id)->lockForUpdate()->first();
            if (!$row || $row->is_deleted) {
                return 'Pin request not found.';
            }

            $part = PromoterPayment::where('user_promoter_id', $row->id)
                ->where('order_id', $orderId)
                ->where('is_deleted', 0)
                ->lockForUpdate()
                ->first();
            if (!$part) {
                return 'That payment does not belong to this request.';
            }

            $why = $this->partRefundBlocker($row, $part);
            if ($why !== null) {
                return $why;
            }

            $reference = trim((string) $reference);
            if ($reference === '') {
                return 'Enter the refund reference from the Omniware dashboard.';
            }

            $part->fill([
                'status'           => PromoterPayment::STATUS_REFUNDED,
                'refunded_at'      => now(),
                'refund_mode'      => PromoterPayment::REFUND_MODE_GATEWAY,
                'refund_reference' => mb_substr($reference, 0, 64),
                'refund_note'      => $note !== null && $note !== '' ? mb_substr($note, 0, 255) : null,
                'refunded_by'      => $actorId,
                'updated_by'       => $actorId,
            ])->save();

            return $part->fresh();
        });
    }

    /**
     * Why this one part cannot be refunded on its own, or null when it can.
     * Shared by refundPart() and the console, which greys the part out.
     */
    public function partRefundBlocker(UserPromoter $promoter, PromoterPayment $part): ?string
    {
        if ((int) $part->status !== PromoterPayment::STATUS_SUCCESS) {
            return 'This payment is not a paid part.';
        }
        if ($part->settled_via === 'offline') {
            return 'Cash / offline payments are refunded with the whole pack.';
        }

        $status = (int) $promoter->status;
        if ($status === UserPromoter::PIN_STATUS_ACTIVATED) {
            return 'The pin is already activated. Refunds are only possible before activation.';
        }
        if (!in_array($status, [UserPromoter::PIN_STATUS_PENDING, UserPromoter::PIN_STATUS_APPROVED], true)) {
            return 'This request is closed.';
        }

        // Pin not issued yet: the pack simply stays open with a bigger balance.
        if ($status === UserPromoter::PIN_STATUS_PENDING) {
            return null;
        }

        // Pin issued: only an overpayment can be handed back on its own.
        $due = $this->amountDue($promoter);
        $remaining = $this->paidTotal((int) $promoter->id) - (float) $part->amount;
        if ($due !== null && $remaining + 0.009 >= $due) {
            return null;
        }
        return 'The pin is issued; refunding only this part would leave the pack underpaid. Refund the whole pack instead.';
    }

    /**
     * What this request has to be paid in total: the price fixed when its
     * first payment started, else the current Product Prices price. Null when
     * the level has no price.
     */
    public function amountDue(UserPromoter $promoter): ?float
    {
        if ($promoter->payable_amount !== null && (float) $promoter->payable_amount > 0) {
            return round((float) $promoter->payable_amount, 2);
        }
        $price = ProductPrice::forLevel($promoter->level);
        return $price && (float) $price->price > 0 ? round((float) $price->price, 2) : null;
    }

    /** Fix the target amount on the request when its first payment starts. */
    public function lockAmountDue(UserPromoter $promoter, float $amount): void
    {
        if ($promoter->payable_amount === null) {
            $promoter->payable_amount = round($amount, 2);
            $promoter->save();
        }
    }

    /** Sum of the successful payments on this request. */
    public function paidTotal(int $userPromoterId): float
    {
        return round((float) PromoterPayment::where('user_promoter_id', $userPromoterId)
            ->where('status', PromoterPayment::STATUS_SUCCESS)
            ->where('is_deleted', 0)
            ->sum('amount'), 2);
    }

    /** What is still left to pay (never negative). */
    public function balance(UserPromoter $promoter): float
    {
        $due = $this->amountDue($promoter);
        return $due === null ? 0.0 : max(0.0, round($due - $this->paidTotal((int) $promoter->id), 2));
    }

    /**
     * True when the request is paid IN FULL: its successful payments (one
     * cash/offline payment, or one or more online parts) add up to the
     * amount due.
     */
    public function isPaid(int $userPromoterId): bool
    {
        $promoter = UserPromoter::find($userPromoterId);
        if (!$promoter) {
            return false;
        }
        $due = $this->amountDue($promoter);
        $paid = $this->paidTotal($userPromoterId);
        return $paid > 0 && $due !== null && $paid + 0.009 >= $due;
    }

    /** True once any money (even one online part) is in on this request. */
    public function hasAnyPayment(int $userPromoterId): bool
    {
        return PromoterPayment::where('user_promoter_id', $userPromoterId)
            ->where('status', PromoterPayment::STATUS_SUCCESS)
            ->where('is_deleted', 0)
            ->exists();
    }

    /** The newest successful payment on this request, or null. */
    public function paidPayment(int $userPromoterId): ?PromoterPayment
    {
        return PromoterPayment::where('user_promoter_id', $userPromoterId)
            ->where('status', PromoterPayment::STATUS_SUCCESS)
            ->where('is_deleted', 0)
            ->orderByDesc('id')
            ->first();
    }

    /** Successful payments on this request, oldest first — the paid parts. */
    public function paidParts(int $userPromoterId)
    {
        return PromoterPayment::where('user_promoter_id', $userPromoterId)
            ->where('status', PromoterPayment::STATUS_SUCCESS)
            ->where('is_deleted', 0)
            ->orderBy('id')
            ->get();
    }

    /**
     * Total of online attempts started in the last $minutes with no result
     * yet — money that may still land and must be counted before letting
     * another part (or cash) start, or the pack could be overpaid.
     */
    public function inFlightAmount(int $userPromoterId, int $minutes = 30): float
    {
        return round((float) PromoterPayment::where('user_promoter_id', $userPromoterId)
            ->where('status', PromoterPayment::STATUS_INITIATED)
            ->where('is_deleted', 0)
            ->where('created_at', '>=', now()->subMinutes($minutes))
            ->sum('amount'), 2);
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
