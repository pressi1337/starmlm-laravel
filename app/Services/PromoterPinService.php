<?php

namespace App\Services;

use App\Models\ProductPrice;
use App\Models\PromoterPayment;
use App\Models\User;
use App\Models\UserPromoter;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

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

    public function __construct(private OmniwareGateway $gateway)
    {
    }

    /**
     * Refund a paid request — allowed only BEFORE the pin is activated.
     *
     * Always everything paid, in the same mode it was paid:
     *   - online: refunded through the Omniware Refund API, one request per
     *     paid payment (a pack paid in parts has several), straight back to
     *     the card / UPI / bank it came from. $manual = true instead records
     *     a refund already made in the Omniware dashboard (needs its reference)
     *     — the fallback while the API is unavailable.
     *   - cash goes back as cash, a bank transfer as a bank transfer
     *     (recorded here; reference needed except for cash).
     *
     * When every payment is refunded the request is closed, its pin voided
     * and the promoter returns to the level held before this upgrade. If the
     * gateway refuses some parts, the ones it accepted stay refunded and the
     * pack stays open: pressing Refund again retries just the rest (safe —
     * each refund has a fixed merchant_refund_id).
     *
     * @return PromoterPayment|string The refunded payment, or why it was refused.
     */
    public function refund(UserPromoter $promoter, ?string $reference, ?string $note, ?int $actorId, bool $manual = false): PromoterPayment|string
    {
        // The row lock is held across the gateway calls on purpose: an
        // activation waits for it and then finds the pack closed, so money
        // can never go back for a pin that gets activated meanwhile.
        return DB::transaction(function () use ($promoter, $reference, $note, $actorId, $manual) {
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

            $payments = PromoterPayment::where('user_promoter_id', $row->id)
                ->where('status', PromoterPayment::STATUS_SUCCESS)
                ->where('is_deleted', 0)
                ->orderBy('id')
                ->lockForUpdate()
                ->get();
            if ($payments->isEmpty()) {
                return 'There is no payment on this request to refund.';
            }

            $online = $payments->first()->settled_via !== 'offline';
            $reference = trim((string) $reference);

            if ($online && !$manual) {
                $failed = [];
                foreach ($payments as $p) {
                    $error = $this->refundThroughGateway($p, $note, $actorId);
                    if ($error !== null) {
                        $failed[] = $p->order_id . ': ' . $error;
                    }
                }
                if ($failed) {
                    $done = $payments->count() - count($failed);
                    return ($done > 0
                        ? "Omniware refunded {$done} of {$payments->count()} payments. Press Refund again to retry the rest. "
                        : 'Omniware did not accept the refund. ')
                        . implode(' ', $failed);
                }
            } else {
                $mode = $online ? PromoterPayment::REFUND_MODE_GATEWAY : (string) $payments->first()->payment_mode;
                if ($reference === '' && $mode !== 'CASH') {
                    return $online
                        ? 'Enter the refund reference from the Omniware dashboard.'
                        : 'Enter the refund reference (UTR / transaction / cheque number).';
                }
                foreach ($payments as $p) {
                    $this->markRefunded($p, $online ? PromoterPayment::REFUND_MODE_GATEWAY : (string) $p->payment_mode,
                        $reference, $note, $actorId);
                }
            }

            $this->closeAndRestoreLevel($row, $actorId);

            return $payments->last()->fresh();
        });
    }

    /**
     * Send one paid online payment's full amount back through the Omniware
     * Refund API and mark it refunded. Null on success, else the reason.
     */
    private function refundThroughGateway(PromoterPayment $p, ?string $note, ?int $actorId): ?string
    {
        if (!$this->gateway->isConfigured()) {
            return 'Online payment is not configured on this server.';
        }
        if (!$p->transaction_id) {
            return 'No gateway transaction ID — refund it in the Omniware dashboard and record it.';
        }

        try {
            $res = $this->gateway->refund(
                (string) $p->transaction_id,
                (float) $p->amount,
                $p->order_id . 'R',
                'Product pack refund' . ($note ? ' - ' . $note : '')
            );
        } catch (Throwable $e) {
            Log::warning('Omniware refund refused', ['order_id' => $p->order_id, 'error' => $e->getMessage()]);
            return $e->getMessage();
        }

        $this->markRefunded($p, PromoterPayment::REFUND_MODE_GATEWAY, (string) ($res['refund_reference_no'] ?? ''), $note, $actorId);
        $p->forceFill([
            'gateway_refund_id' => $res['refund_id'],
            'refund_status'     => 'initiated',
        ])->save();

        return null;
    }

    private function markRefunded(PromoterPayment $p, string $mode, string $reference, ?string $note, ?int $actorId): void
    {
        $p->fill([
            'status'           => PromoterPayment::STATUS_REFUNDED,
            'refunded_at'      => now(),
            'refund_mode'      => $mode,
            'refund_reference' => $reference !== '' ? mb_substr($reference, 0, 64) : null,
            'refund_note'      => $note !== null && $note !== '' ? mb_substr($note, 0, 255) : null,
            'refunded_by'      => $actorId,
            'updated_by'       => $actorId,
        ])->save();
    }

    /** Void the request and its pin; back to the level held before it. */
    private function closeAndRestoreLevel(UserPromoter $row, ?int $actorId): void
    {
        $row->status = UserPromoter::PROMOTER_STATUS_CLOSED;
        $row->pin = null;
        $row->updated_by = $actorId;
        $row->save();

        // The newest activated cycle, or no level at all.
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
    }

    /**
     * Ask Omniware how a gateway refund is going and store its status
     * (e.g. "Customer Refunded") and the bank's reference once it has one.
     *
     * @return PromoterPayment|string the updated payment, or why it failed.
     */
    public function refreshRefundStatus(PromoterPayment $p): PromoterPayment|string
    {
        if (!$p->gateway_refund_id || !$p->transaction_id) {
            return 'This refund was not made through the gateway.';
        }
        try {
            $rows = $this->gateway->refundStatus((string) $p->transaction_id);
        } catch (Throwable $e) {
            return 'Could not check the refund: ' . $e->getMessage();
        }

        $mine = collect($rows)->first(fn ($r) => (string) ($r['refund_id'] ?? '') === (string) $p->gateway_refund_id
            || (string) ($r['merchant_refund_id'] ?? '') === $p->order_id . 'R');

        $p->refund_checked_at = now();
        if ($mine) {
            if (!empty($mine['refund_status'])) {
                $p->refund_status = mb_substr((string) $mine['refund_status'], 0, 40);
            }
            if (!empty($mine['refund_reference_no'])) {
                $p->refund_reference = mb_substr((string) $mine['refund_reference_no'], 0, 64);
            }
        }
        $p->save();

        return $p->fresh();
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
    public function refundPart(UserPromoter $promoter, string $orderId, ?string $reference, ?string $note, ?int $actorId, bool $manual = false): PromoterPayment|string
    {
        return DB::transaction(function () use ($promoter, $orderId, $reference, $note, $actorId, $manual) {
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

            if (!$manual) {
                $error = $this->refundThroughGateway($part, $note, $actorId);
                if ($error !== null) {
                    return 'Omniware did not accept the refund: ' . $error;
                }
                return $part->fresh();
            }

            $reference = trim((string) $reference);
            if ($reference === '') {
                return 'Enter the refund reference from the Omniware dashboard.';
            }
            $this->markRefunded($part, PromoterPayment::REFUND_MODE_GATEWAY, $reference, $note, $actorId);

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
        // The admin's total pack price, never sales price x boxes: invoices
        // bill per box, but the promoter pays one exact, rounded figure.
        return ProductPrice::forLevel($promoter->level)?->packPrice();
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
