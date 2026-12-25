<?php

namespace App\Services;

use App\Models\ContinuityPurchase;
use App\Models\Partner;
use App\Models\PartnerWalletTransaction;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * The ONLY code that changes partners.wallet_balance.
 *
 * Every operation runs in one DB transaction that first locks the partner row
 * with SELECT ... FOR UPDATE, so two operations on the same wallet serialise
 * (a recharge and an approval, two approvals, two link purchases). Lock order
 * is always partner, then purchase, so two operations can never deadlock on
 * each other.
 *
 * Each change writes one immutable partner_wallet_transactions row whose
 * balance_after is the new wallet balance; replaying the ledger in id order
 * reproduces partners.wallet_balance exactly.
 *
 * All arithmetic is bcmath on 2-decimal strings (App\Services\Money).
 */
class PartnerWallet
{
    /** Lock a live partner row. Must be called inside a transaction. */
    public function lockPartner(int $partnerId): ?Partner
    {
        return Partner::where('id', $partnerId)
            ->where('is_deleted', 0)
            ->lockForUpdate()
            ->first();
    }

    /**
     * Admin recharge: credit the wallet. Amount must already be validated as
     * a positive 2-decimal string.
     */
    public function recharge(int $partnerId, string $amount, ?string $reference, ?string $remarks, int $adminId): PartnerWalletTransaction
    {
        return DB::transaction(function () use ($partnerId, $amount, $reference, $remarks, $adminId) {
            $partner = $this->lockPartner($partnerId);
            if (!$partner) {
                throw new PartnerWalletException('not_found', 'Partner not found', 404);
            }

            return $this->write($partner, PartnerWalletTransaction::TYPE_RECHARGE, PartnerWalletTransaction::DIRECTION_CREDIT, $amount, [
                'reference'  => $reference,
                'remarks'    => $remarks,
                'actor_type' => PartnerWalletTransaction::ACTOR_ADMIN,
                'created_by' => $adminId,
            ]);
        });
    }

    /**
     * Admin correction or withdrawal, written like every other wallet change
     * (partner row locked, immutable ledger line with balance_after).
     *
     *   adjustment_credit  correction that adds money (e.g. a wrong debit)
     *   adjustment_debit   correction that takes money out
     *   withdrawal         balance paid back to the partner (e.g. on exit)
     *
     * A debit larger than the balance is refused and nothing is written.
     */
    public function adjust(int $partnerId, string $kind, string $amount, ?string $reference, string $remarks, int $adminId): PartnerWalletTransaction
    {
        [$type, $direction] = match ($kind) {
            'adjustment_credit' => [PartnerWalletTransaction::TYPE_ADJUSTMENT, PartnerWalletTransaction::DIRECTION_CREDIT],
            'adjustment_debit' => [PartnerWalletTransaction::TYPE_ADJUSTMENT, PartnerWalletTransaction::DIRECTION_DEBIT],
            'withdrawal' => [PartnerWalletTransaction::TYPE_WITHDRAWAL, PartnerWalletTransaction::DIRECTION_DEBIT],
            default => throw new \InvalidArgumentException('Unknown adjustment kind ' . $kind),
        };

        return DB::transaction(function () use ($partnerId, $type, $direction, $amount, $reference, $remarks, $adminId) {
            $partner = $this->lockPartner($partnerId);
            if (!$partner) {
                throw new PartnerWalletException('not_found', 'Partner not found', 404);
            }
            if ($direction === PartnerWalletTransaction::DIRECTION_DEBIT && Money::cmp($partner->walletBalance(), Money::of($amount)) < 0) {
                throw new PartnerWalletException('insufficient_balance',
                    'Wallet balance ' . $partner->walletBalance() . ' is below ' . Money::of($amount) . '; nothing was deducted');
            }

            return $this->write($partner, $type, $direction, $amount, [
                'reference'  => $reference,
                'remarks'    => $remarks,
                'actor_type' => PartnerWalletTransaction::ACTOR_ADMIN,
                'created_by' => $adminId,
            ]);
        });
    }

    /**
     * Partner approves a pending manual purchase: freeze the percentage,
     * compute the commission, refuse if the wallet cannot cover it, debit.
     *
     * Decided once: the purchase row is locked and the status change is a
     * conditional UPDATE ... WHERE status = pending, so a second approve (or a
     * reject racing an approve) finds nothing to change and is refused.
     *
     * @return array{purchase: ContinuityPurchase, wallet_balance_after: string}
     */
    public function approve(int $purchaseId, int $partnerId): array
    {
        return DB::transaction(function () use ($purchaseId, $partnerId) {
            $partner = $this->lockPartner($partnerId);
            if (!$partner) {
                throw new PartnerWalletException('not_found', 'Partner not found', 404);
            }
            $purchase = $this->lockPurchase($purchaseId, $partnerId);

            $pct = $partner->commissionPct();
            $commission = Money::commission(Money::of($purchase->amount), $pct);

            if (Money::cmp($partner->walletBalance(), $commission) < 0) {
                throw $this->insufficient($partner->walletBalance(), $commission);
            }

            $this->decide($purchase, ContinuityPurchase::STATUS_APPROVED, [
                'commission_pct'    => $pct,
                'commission_amount' => $commission,
            ]);

            if (!Money::isZero($commission)) {
                $this->write($partner, PartnerWalletTransaction::TYPE_COMMISSION_DEBIT, PartnerWalletTransaction::DIRECTION_DEBIT, $commission, [
                    'continuity_purchase_id' => $purchase->id,
                    'user_id'                => $purchase->user_id,
                    'reference'              => $purchase->purchase_ref,
                    'remarks'                => 'Commission ' . $pct . '% on ' . Money::of($purchase->amount),
                    'actor_type'             => PartnerWalletTransaction::ACTOR_PARTNER,
                    'created_by'             => null,
                ]);
            }

            return ['purchase' => $purchase->fresh(), 'wallet_balance_after' => $partner->walletBalance()];
        });
    }

    /** Partner rejects a pending manual purchase. No money moves. */
    public function reject(int $purchaseId, int $partnerId, string $reason): ContinuityPurchase
    {
        return DB::transaction(function () use ($purchaseId, $partnerId, $reason) {
            if (!$this->lockPartner($partnerId)) {
                throw new PartnerWalletException('not_found', 'Partner not found', 404);
            }
            $purchase = $this->lockPurchase($purchaseId, $partnerId);
            $this->decide($purchase, ContinuityPurchase::STATUS_REJECTED, ['rejection_reason' => $reason]);

            return $purchase->fresh();
        });
    }

    /**
     * A delivered Starpoint order for an active member (link hub, contract
     * §4): record it approved and debit the commission, or refuse with
     * insufficient_balance and write nothing.
     *
     * @param  array{order_number:string, invoice_number:?string, bill_amount:string, purchased_at:string, items:array, item_count:?int, event_id:string}  $order
     * @return array<string, string> the `data` of the 201 response
     */
    public function recordLinkPurchase(int $partnerId, int $userId, array $order): array
    {
        return DB::transaction(function () use ($partnerId, $userId, $order) {
            $partner = $this->lockPartner($partnerId);
            if (!$partner) {
                throw new PartnerWalletException('partner_not_found', 'Partner not found');
            }

            $existing = ContinuityPurchase::where('partner_id', $partner->id)
                ->where('external_ref', $order['order_number'])
                ->first();
            if ($existing) {
                throw new PartnerWalletException('duplicate', 'Order already recorded', 409, [
                    'outcome'           => 'recorded',
                    'purchase_ref'      => $existing->purchase_ref,
                    'commission_amount' => Money::of($existing->commission_amount),
                ]);
            }

            $amount = Money::of($order['bill_amount']);
            $pct = $partner->commissionPct();
            $commission = Money::commission($amount, $pct);

            if (Money::cmp($partner->walletBalance(), $commission) < 0) {
                throw $this->insufficient($partner->walletBalance(), $commission);
            }

            $purchasedAt = Carbon::parse($order['purchased_at'])->setTimezone(config('app.timezone'));

            $purchase = new ContinuityPurchase();
            $purchase->partner_id = $partner->id;
            $purchase->user_id = $userId;
            $purchase->amount = $amount;
            $purchase->purchase_date = $purchasedAt->toDateString();
            $purchase->bill_images = [];
            $purchase->source = ContinuityPurchase::SOURCE_STARPOINT;
            $purchase->external_ref = $order['order_number'];
            $purchase->invoice_number = $order['invoice_number'] ?? null;
            $purchase->meta = [
                'event_id'     => $order['event_id'],
                'purchased_at' => $order['purchased_at'],
                'item_count'   => $order['item_count'] ?? null,
                'items'        => $order['items'] ?? [],
            ];
            $purchase->status = ContinuityPurchase::STATUS_APPROVED;
            $purchase->commission_pct = $pct;
            $purchase->commission_amount = $commission;
            $purchase->commission_reversed = '0.00';
            $purchase->decided_by = ContinuityPurchase::DECIDED_BY_SYSTEM;
            $purchase->decided_at = now();
            $purchase->is_active = 1;
            $purchase->is_deleted = 0;
            $purchase->save();
            $purchase->purchase_ref = ContinuityPurchase::refFor($purchase->id);
            $purchase->save();

            if (!Money::isZero($commission)) {
                $this->write($partner, PartnerWalletTransaction::TYPE_COMMISSION_DEBIT, PartnerWalletTransaction::DIRECTION_DEBIT, $commission, [
                    'continuity_purchase_id' => $purchase->id,
                    'user_id'                => $userId,
                    'reference'              => $order['order_number'],
                    'remarks'                => 'Commission ' . $pct . '% on ' . $amount . ' (Starpoint order)',
                    'actor_type'             => PartnerWalletTransaction::ACTOR_SYSTEM,
                    'created_by'             => null,
                ]);
            }

            return [
                'outcome'              => 'recorded',
                'purchase_ref'         => $purchase->purchase_ref,
                'commission_pct'       => $pct,
                'commission_amount'    => $commission,
                'wallet_balance_after' => $partner->walletBalance(),
            ];
        });
    }

    /**
     * A refunded return on a recorded Starpoint order: credit back
     * round_half_up(reversed_amount x pct_at_purchase / 100, 2), capped so a
     * purchase's reversals never add up to more than its commission debit.
     * Idempotent per return_number (unique partner_id + external_ref).
     *
     * @param  array{order_number:string, return_number:string, reversed_amount:string}  $return
     * @return array<string, string> the `data` of the 200 response
     */
    public function reverseLinkPurchase(int $partnerId, array $return): array
    {
        return DB::transaction(function () use ($partnerId, $return) {
            $partner = $this->lockPartner($partnerId);
            if (!$partner) {
                throw new PartnerWalletException('partner_not_found', 'Partner not found');
            }

            $purchase = ContinuityPurchase::where('partner_id', $partner->id)
                ->where('external_ref', $return['order_number'])
                ->where('is_deleted', 0)
                ->lockForUpdate()
                ->first();
            if (!$purchase || (int) $purchase->status !== ContinuityPurchase::STATUS_APPROVED) {
                throw new PartnerWalletException('not_found', 'No recorded purchase for order ' . $return['order_number']);
            }

            $previous = PartnerWalletTransaction::where('partner_id', $partner->id)
                ->where('external_ref', $return['return_number'])
                ->first();
            if ($previous) {
                throw new PartnerWalletException('duplicate', 'Return already reversed', 409, [
                    'outcome'             => 'reversed',
                    'purchase_ref'        => $purchase->purchase_ref,
                    'commission_reversed' => Money::of($previous->amount),
                ]);
            }

            $reversedAmount = Money::of($return['reversed_amount']);
            if (Money::cmp($reversedAmount, Money::of($purchase->amount)) > 0) {
                throw new PartnerWalletException(
                    'reversed_amount_exceeds_bill',
                    'Reversed amount ' . $reversedAmount . ' is more than the bill amount ' . Money::of($purchase->amount)
                );
            }

            $wanted = Money::commission($reversedAmount, Money::of($purchase->commission_pct));
            $remaining = Money::sub(Money::of($purchase->commission_amount), Money::of($purchase->commission_reversed));
            $reversal = Money::min($wanted, Money::cmp($remaining, '0') > 0 ? $remaining : '0.00');

            if (!Money::isZero($reversal)) {
                $this->write($partner, PartnerWalletTransaction::TYPE_COMMISSION_REVERSAL, PartnerWalletTransaction::DIRECTION_CREDIT, $reversal, [
                    'continuity_purchase_id' => $purchase->id,
                    'user_id'                => $purchase->user_id,
                    'reference'              => $return['order_number'],
                    'external_ref'           => $return['return_number'],
                    'remarks'                => 'Return ' . $return['return_number'] . ' of ' . $reversedAmount,
                    'actor_type'             => PartnerWalletTransaction::ACTOR_SYSTEM,
                    'created_by'             => null,
                ]);

                ContinuityPurchase::where('id', $purchase->id)->update([
                    'commission_reversed' => Money::add(Money::of($purchase->commission_reversed), $reversal),
                ]);
            }

            return [
                'outcome'              => 'reversed',
                'purchase_ref'         => $purchase->purchase_ref,
                'commission_reversed'  => $reversal,
                'wallet_balance_after' => $partner->walletBalance(),
            ];
        });
    }

    // ---------------------------------------------------------------------

    private function lockPurchase(int $purchaseId, int $partnerId): ContinuityPurchase
    {
        $purchase = ContinuityPurchase::where('id', $purchaseId)
            ->where('partner_id', $partnerId)
            ->where('is_deleted', 0)
            ->lockForUpdate()
            ->first();
        if (!$purchase) {
            throw new PartnerWalletException('not_found', 'Purchase not found', 404);
        }
        if ((int) $purchase->status !== ContinuityPurchase::STATUS_PENDING) {
            throw new PartnerWalletException('already_decided', 'This purchase has already been ' . $purchase->statusLabel(), 409);
        }

        return $purchase;
    }

    /** pending -> $status, guarded by the WHERE so it can only ever happen once. */
    private function decide(ContinuityPurchase $purchase, int $status, array $extra): void
    {
        $changed = ContinuityPurchase::where('id', $purchase->id)
            ->where('status', ContinuityPurchase::STATUS_PENDING)
            ->update(array_merge([
                'status'     => $status,
                'decided_by' => ContinuityPurchase::DECIDED_BY_PARTNER,
                'decided_at' => now(),
            ], $extra));

        if ($changed !== 1) {
            throw new PartnerWalletException('already_decided', 'This purchase has already been decided', 409);
        }
    }

    private function insufficient(string $balance, string $commission): PartnerWalletException
    {
        return new PartnerWalletException(
            'insufficient_balance',
            'Partner wallet balance ' . $balance . ' is below commission ' . $commission
        );
    }

    /**
     * Apply one ledger line to a LOCKED partner: compute the new balance,
     * insert the immutable transaction with balance_after, store the balance.
     * A debit can never take the wallet below zero.
     */
    private function write(Partner $partner, string $type, string $direction, string $amount, array $attributes): PartnerWalletTransaction
    {
        $amount = Money::of($amount);
        if (Money::cmp($amount, '0') <= 0) {
            throw new \InvalidArgumentException('A wallet transaction amount must be positive');
        }

        $before = $partner->walletBalance();
        $after = $direction === PartnerWalletTransaction::DIRECTION_CREDIT
            ? Money::add($before, $amount)
            : Money::sub($before, $amount);
        if (Money::cmp($after, '0') < 0) {
            throw $this->insufficient($before, $amount);
        }

        $txn = new PartnerWalletTransaction();
        $txn->partner_id = $partner->id;
        $txn->type = $type;
        $txn->direction = $direction;
        $txn->amount = $amount;
        $txn->balance_after = $after;
        foreach ($attributes as $key => $value) {
            $txn->{$key} = $value;
        }
        $txn->save();

        Partner::where('id', $partner->id)->update(['wallet_balance' => $after]);
        $partner->wallet_balance = $after;

        return $txn;
    }
}
