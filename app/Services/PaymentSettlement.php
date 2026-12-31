<?php

namespace App\Services;

use App\Models\ProductPrice;
use App\Models\PromoterPayment;
use App\Models\UserPromoter;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Applies Omniware results to PromoterPayment rows. Shared by the gateway
 * return (browser), the server-to-server callback, and the status re-check.
 */
class PaymentSettlement
{
    public function __construct(
        private OmniwareGateway $gateway,
        private PromoterPinService $pins,
    ) {
    }

    /**
     * Apply a gateway result to a payment attempt. Idempotent and race-safe:
     * the browser return and the server callback can arrive together.
     *
     * @param bool|null $hashVerified true when $data's hash was checked, null
     *                                when it came from the Status API.
     */
    public function settle(PromoterPayment $payment, array $data, string $via, ?bool $hashVerified = null): PromoterPayment
    {
        return DB::transaction(function () use ($payment, $data, $via, $hashVerified) {
            // Request first, then the payment — the same order refunds and
            // new payments lock in, so they queue instead of deadlocking.
            // Holding the request lock also means two parts settling at the
            // same moment are counted one after the other, so the one that
            // completes the pack always sees the other and issues the pin.
            if ($payment->user_promoter_id) {
                UserPromoter::whereKey($payment->user_promoter_id)->lockForUpdate()->first();
            }
            $row = PromoterPayment::whereKey($payment->id)->lockForUpdate()->first();

            if (in_array((int) $row->status, [PromoterPayment::STATUS_SUCCESS, PromoterPayment::STATUS_REFUNDED], true)) {
                // Never downgrade a settled success, and never let a late or
                // replayed gateway message un-refund a refunded payment.
                return $row;
            }

            $status = PromoterPayment::statusFromGatewayCode($data['response_code'] ?? null);

            // What the merchant asked for — amount_orig when the account passes
            // a convenience fee to the customer, else amount.
            $charged = (float) ($data['amount_orig'] ?? $data['amount'] ?? 0);
            if ($status === PromoterPayment::STATUS_SUCCESS && abs($charged - (float) $row->amount) > 0.009) {
                Log::critical('Omniware amount mismatch', [
                    'order_id' => $row->order_id, 'expected' => $row->amount, 'got' => $charged,
                ]);
                $status = PromoterPayment::STATUS_FAILED;
                $data['error_desc'] = 'Amount mismatch: expected ' . $row->amount . ', got ' . $charged;
            }

            unset($data['hash']);
            $row->fill([
                'status'           => $status,
                'transaction_id'   => $data['transaction_id'] ?? $row->transaction_id,
                'response_code'    => isset($data['response_code']) && $data['response_code'] !== '' ? (int) $data['response_code'] : $row->response_code,
                'response_message' => isset($data['response_message']) ? mb_substr((string) $data['response_message'], 0, 255) : $row->response_message,
                'error_desc'       => isset($data['error_desc']) ? mb_substr((string) $data['error_desc'], 0, 500) : $row->error_desc,
                'payment_mode'     => $data['payment_mode'] ?? $data['payment_method'] ?? $row->payment_mode,
                'payment_channel'  => $data['payment_channel'] ?? $row->payment_channel,
                'payment_datetime' => $data['payment_datetime'] ?? $row->payment_datetime,
                'gateway_response' => $data,
            ]);
            if ($hashVerified !== null) {
                $row->hash_verified = $hashVerified ? 1 : 0;
            }
            if ($status !== PromoterPayment::STATUS_INITIATED) {
                $row->settled_via = $via;
            }
            if ($status === PromoterPayment::STATUS_SUCCESS) {
                $row->paid_at = now();
            }
            $row->save();

            // Money is in. Online payments may come in parts, so the pin is
            // issued only once the parts add up to the amount due — then at
            // once, so the promoter is not left waiting for an admin.
            // PromoterPinService is idempotent, so the return and the callback
            // racing here is harmless.
            if ($status === PromoterPayment::STATUS_SUCCESS) {
                $promoter = UserPromoter::find($row->user_promoter_id);
                $due = $promoter ? $this->pins->amountDue($promoter) : null;
                $paid = $this->pins->paidTotal((int) $row->user_promoter_id);

                if ($due !== null && $paid - $due > 0.009) {
                    Log::critical('Plan overpaid — refund the excess', [
                        'order_id' => $row->order_id, 'user_promoter_id' => $row->user_promoter_id,
                        'due' => $due, 'paid' => $paid,
                    ]);
                }

                if (!$promoter || $promoter->is_deleted
                    || (int) $promoter->status !== UserPromoter::PIN_STATUS_PENDING) {
                    // Paid, but the request was rejected/closed meanwhile. The
                    // money must be refunded or the pin issued by hand.
                    Log::critical('Plan payment succeeded for a request that is not pending', [
                        'order_id'         => $row->order_id,
                        'user_promoter_id' => $row->user_promoter_id,
                        'request_status'   => $promoter?->status,
                    ]);
                } elseif ($due !== null && $paid + 0.009 >= $due) {
                    $this->pins->generate($promoter);
                }
                // else: a part payment — the balance is still open.
            }

            return $row;
        });
    }

    /**
     * Ask the gateway for the truth about one attempt. Never throws.
     *
     * @return array{0: PromoterPayment, 1: array, 2: ?string} payment, raw rows, lookup error
     */
    public function reconcile(PromoterPayment $payment, ?int $timeout = null): array
    {
        try {
            $rows = $this->gateway->fetchStatus($payment->order_id, $timeout);
        } catch (Throwable $e) {
            // Most commonly: this server's IP isn't whitelisted with Omniware yet.
            Log::info('Omniware status lookup unavailable', ['order_id' => $payment->order_id, 'error' => $e->getMessage()]);
            return [$payment, [], $e->getMessage()];
        }

        if (!$rows) {
            return [$payment, [], null];
        }

        // Prefer a successful transaction if the payer tried more than once on
        // the same payment page; otherwise take the latest.
        $pick = collect($rows)->first(fn ($r) => (string) ($r['response_code'] ?? '') === '0') ?? end($rows);

        return [$this->settle($payment, $pick, 'status_api'), $rows, null];
    }

    /** Cache flag set while the Status API refuses us (IP not whitelisted…). */
    public const RECHECK_BLOCKED_KEY = 'omniware_recheck_blocked';

    /**
     * Safety net for results that never reached us: the payer closed the app
     * before the gateway sent the browser back, and no callback arrived.
     * Without this the money is taken but the payment stays "pending" and no
     * pin is issued.
     *
     * Asks the gateway about every attempt still INITIATED that is between
     * $minAgeMinutes (give the normal return/callback a chance first) and
     * $maxHours old, oldest first, and records the real result — a success
     * issues the pin as usual (settle()).
     *
     * Stops at the first lookup error and backs off for 30 minutes: the usual
     * cause is the server IP not being whitelisted yet, and hammering the
     * gateway would not change that. Safe to run from several places at once
     * (settle() is idempotent and locked).
     *
     * Every run writes one line to storage/logs/scheduler-YYYY-MM-DD.log
     * ($source says who ran it: schedule, sweep or manual).
     *
     * @return array{checked:int, settled:int, error:?string, skipped:bool}
     */
    public function recheckPending(int $limit = 50, int $maxHours = 48, int $minAgeMinutes = 2, string $source = 'manual'): array
    {
        $result = ['checked' => 0, 'settled' => 0, 'error' => null, 'skipped' => false];

        if (!$this->gateway->isConfigured()) {
            $result['skipped'] = true;
            $this->logRun($source, 'skipped: gateway not configured');
            return $result;
        }
        if (Cache::has(self::RECHECK_BLOCKED_KEY)) {
            $result['skipped'] = true;
            $this->logRun($source, 'skipped: paused after a lookup error (' . Cache::get(self::RECHECK_BLOCKED_KEY) . ')');
            return $result;
        }

        $pending = PromoterPayment::where('status', PromoterPayment::STATUS_INITIATED)
            ->where('is_deleted', 0)
            ->whereNull('settled_via')
            ->where('created_at', '<=', now()->subMinutes($minAgeMinutes))
            ->where('created_at', '>=', now()->subHours($maxHours))
            ->orderBy('id')
            ->limit($limit)
            ->get();

        foreach ($pending as $payment) {
            [$fresh, , $error] = $this->reconcile($payment, 10);
            $result['checked']++;
            if ($error !== null) {
                $result['error'] = $error;
                Cache::put(self::RECHECK_BLOCKED_KEY, $error, now()->addMinutes(30));
                Log::warning('Omniware payment re-check paused for 30 minutes', ['error' => $error]);
                break;
            }
            if ($fresh->isFinal()) {
                $result['settled']++;
                Log::info('Pending payment settled by re-check', [
                    'order_id' => $fresh->order_id, 'status' => $fresh->status,
                ]);
                $this->logRun($source, 'settled ' . $fresh->order_id . ' as '
                    . (PromoterPayment::STATUS_LABELS[(int) $fresh->status] ?? $fresh->status));
            }
        }

        $this->logRun($source, "pending={$pending->count()} checked={$result['checked']} settled={$result['settled']}"
            . ($result['error'] !== null ? ' error="' . $result['error'] . '" (paused 30 min)' : ''));

        return $result;
    }

    private function logRun(string $source, string $message): void
    {
        try {
            Log::channel('scheduler')->info("payments:recheck [{$source}] {$message}");
        } catch (Throwable) {
            // Logging must never break a payment check.
        }
    }

    /**
     * Form body exactly as the gateway sent it. Laravel's TrimStrings /
     * ConvertEmptyStringsToNull middleware rewrite $request->all(), and the
     * hash must be computed over what the gateway actually signed.
     */
    public function gatewayPayload(Request $request): array
    {
        $raw = (string) $request->getContent();
        if ($raw !== '' && str_contains((string) $request->header('Content-Type'), 'application/x-www-form-urlencoded')) {
            parse_str($raw, $parsed);
            if (is_array($parsed) && $parsed) {
                return $parsed;
            }
        }
        return array_map(fn ($v) => $v ?? '', $request->all());
    }

    /** Public origin of this API that the gateway posts results to. */
    private function base(Request $request): string
    {
        $base = (string) config('services.omniware.callback_base_url');
        return rtrim($base !== '' ? $base : $request->getSchemeAndHttpHost(), '/');
    }

    public function returnUrl(Request $request): string
    {
        return $this->base($request) . '/api/v1/payments/omniware/return';
    }

    public function callbackUrl(Request $request): string
    {
        return $this->base($request) . '/api/v1/payments/omniware/callback';
    }

    /** A payment as the app and console see it. Never the raw gateway payload. */
    public function present(PromoterPayment $p): array
    {
        return [
            'order_id'         => $p->order_id,
            'amount'           => (float) $p->amount,
            'currency'         => $p->currency,
            'mode'             => $p->mode,
            'level'            => (int) $p->level,
            'level_label'      => ProductPrice::levelLabel($p->level),
            'status'           => (int) $p->status,
            'status_label'     => PromoterPayment::STATUS_LABELS[(int) $p->status] ?? 'pending',
            'transaction_id'   => $p->transaction_id,
            'response_code'    => $p->response_code,
            'response_message' => $p->response_message,
            'error_desc'       => $p->error_desc,
            'payment_mode'     => $p->payment_mode,
            'payment_channel'  => $p->payment_channel,
            'payment_datetime' => $p->payment_datetime,
            'settled_via'      => $p->settled_via,
            'is_offline'       => $p->settled_via === 'offline',
            'offline_note'     => $p->offline_note,
            'hash_verified'    => $p->hash_verified === null ? null : (bool) $p->hash_verified,
            'paid_at'          => $p->paid_at,
            'refunded_at'      => $p->refunded_at,
            'refund_mode'      => $p->refund_mode,
            'refund_reference' => $p->refund_reference,
            'refund_note'      => $p->refund_note,
            // Gateway refunds: Omniware's refund id and its status text
            // ('initiated' until checked, then e.g. "Customer Refunded").
            'gateway_refund_id' => $p->gateway_refund_id,
            'refund_status'     => $p->refund_status,
            'refund_checked_at' => $p->refund_checked_at,
            'created_at'       => $p->created_at,
        ];
    }
}
