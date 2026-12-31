<?php

namespace App\Http\Controllers\V1\Api;

use App\Http\Controllers\Controller;
use App\Models\PolicyPage;
use App\Models\ProductPrice;
use App\Models\PromoterPayment;
use App\Models\User;
use App\Models\UserPromoter;
use App\Services\OmniwareGateway;
use App\Services\PaymentSettlement;
use App\Services\PromoterPinService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Validator;
use Throwable;

/**
 * Plan payments for a promoter upgrade.
 *
 * Where this sits in the promoter flow:
 *   request upgrade -> terms raised -> terms accepted -> PAY HERE -> pin
 *   issued automatically -> user activates the pin.
 *
 * The amount due is the Product Prices total pack price for the level (not
 * sales price x boxes; invoices keep billing per box), read on
 * the server and fixed on the request when its first payment starts.
 *
 * ONLINE may be paid in parts (e.g. 5,000 as 2,000 + 1,000 + 2,000): the
 * client says how much of the balance to pay now, and the server only checks
 * it fits (>= the minimum part, <= the balance). When the parts add up to the
 * amount due the pin is issued on its own (PaymentSettlement).
 *
 * CASH is one full payment that an admin records, which unblocks Generate Pin.
 *
 * Never both: once any online part is paid the pack is online-only, and a
 * pack recorded in cash is paid in full.
 */
class PromoterPaymentController extends Controller
{
    /** Offline payment methods an admin may record. */
    private const OFFLINE_MODES = ['CASH', 'UPI', 'BANK', 'CHEQUE'];

    /**
     * Smallest online part, in rupees (config services.omniware.min_part,
     * env OMNIWARE_MIN_PART — temporarily 1 for testing, 100 for go-live).
     * A balance below it is paid in one go.
     */
    /**
     * Payment tabs to show on Omniware's page (config payment_options), as
     * the comma list the gateway expects, or null for all of them. Unknown
     * values are dropped so a typo in .env cannot break every payment.
     */
    private function paymentOptions(): ?string
    {
        $allowed = ['cc', 'nb', 'upi', 'w', 'atm', 'dp'];
        $picked = array_values(array_unique(array_filter(
            array_map(fn ($o) => strtolower(trim($o)), explode(',', (string) config('services.omniware.payment_options', ''))),
            fn ($o) => in_array($o, $allowed, true)
        )));
        return $picked ? implode(',', $picked) : null;
    }

    private function minPart(): float
    {
        return max(1.0, (float) config('services.omniware.min_part', 100));
    }

    public function __construct(
        private OmniwareGateway $gateway,
        private PaymentSettlement $settlement,
        private PromoterPinService $pins,
    ) {
    }

    /**
     * GET promoter-payment/summary — everything the app's payment screen
     * needs: the open request, what it costs, whether it is paid, and the
     * payer details to prefill.
     */
    public function summary()
    {
        $user = User::find(Auth::id());
        $promoter = $this->latestRequest((int) $user->id);

        if (!$promoter) {
            return $this->ok([
                'request'          => null,
                'product'          => null,
                'terms_accepted'   => false,
                'payment_required' => false,
                'paid'             => false,
                'payment'          => null,
                'last_attempt'     => null,
                'payer'            => $this->payerDefaults($user),
                'gateway'          => $this->gatewayInfo(),
            ]);
        }

        // The last attempt may have been paid with no result reaching us (the
        // app closed before returning). Ask the gateway now — at most once a
        // minute per attempt, with a short timeout — so the screen shows the
        // truth and a completed pack gets its pin.
        $this->recheckOpenAttempt((int) $promoter->id);

        $price = ProductPrice::forLevel($promoter->level);
        $due = $this->pins->amountDue($promoter);
        $paidAmount = $this->pins->paidTotal((int) $promoter->id);
        $balance = $due === null ? 0.0 : max(0.0, round($due - $paidAmount, 2));
        $fullyPaid = $paidAmount > 0 && $due !== null && $balance <= 0.009;
        $paid = $fullyPaid ? $this->pins->paidPayment((int) $promoter->id) : null;
        $parts = $this->pins->paidParts((int) $promoter->id);
        $last = PromoterPayment::where('user_promoter_id', $promoter->id)
            ->where('is_deleted', 0)
            ->orderByDesc('id')
            ->first();
        $refunded = PromoterPayment::where('user_promoter_id', $promoter->id)
            ->where('status', PromoterPayment::STATUS_REFUNDED)
            ->where('is_deleted', 0)
            ->orderByDesc('id')
            ->first();

        return $this->ok([
            'request' => [
                'id'          => (int) $promoter->id,
                'level'       => (int) $promoter->level,
                'level_label' => ProductPrice::levelLabel($promoter->level),
                'status'      => (int) $promoter->status,
                'created_at'  => $promoter->created_at,
            ],
            'product' => $price ? [
                'name'  => $price->product_name,
                // The pack total the promoter pays, beside the MRP of the same
                // pack (MRP is per product, so x products in the pack). The
                // MRP is only shown when it is above what they pay.
                'price'     => $price->packPrice(),
                'pack_size' => ProductPrice::packSize($promoter->level),
                'mrp'       => ($mrp = $price->packMrp()) !== null && $mrp > (float) ($price->packPrice() ?? 0)
                    ? $mrp : null,
            ] : null,
            // Terms come before payment; the app keeps the Pay button closed
            // until the user has accepted them.
            'terms_accepted'   => (int) $user->promoter_status === User::PROMOTER_STATUS_ACCEPTED_TERM,
            // Only an unpaid request still waiting for a pin needs paying. A
            // paid one has already been issued its pin, so it is no longer
            // PENDING and the app shows nothing to pay.
            'payment_required' => !$fullyPaid && (int) $promoter->status === UserPromoter::PIN_STATUS_PENDING,
            'paid'             => $fullyPaid,
            // Part payments (online only): what is due, what is in, what is left.
            'amount_due'       => $due,
            'paid_amount'      => $paidAmount,
            'balance'          => $balance,
            'min_part'         => min($this->minPart(), $balance),
            'in_flight'        => $this->pins->inFlightAmount((int) $promoter->id),
            'parts'            => $parts->map(fn ($p) => $this->settlement->present($p))->values(),
            // Parts refunded on their own while the pack stayed open.
            'refunded_parts'   => (int) $promoter->status === UserPromoter::PROMOTER_STATUS_CLOSED ? [] : PromoterPayment::where('user_promoter_id', $promoter->id)
                ->where('status', PromoterPayment::STATUS_REFUNDED)
                ->where('is_deleted', 0)
                ->orderBy('id')
                ->get()
                ->map(fn ($p) => $this->settlement->present($p))
                ->values(),
            // Once an online part is paid the rest must be online too.
            'choice_locked'    => $paidAmount > 0,
            'payment'          => $paid ? $this->settlement->present($paid) : null,
            'refund'           => $refunded ? $this->settlement->present($refunded) : null,
            // ONLINE (default) or CASH — how the promoter chose to pay.
            'payment_choice'   => $promoter->payment_choice ?: UserPromoter::PAYMENT_CHOICE_ONLINE,
            // When the cash request was submitted (CASH only).
            'cash_requested_at' => $promoter->payment_choice === UserPromoter::PAYMENT_CHOICE_CASH
                ? $promoter->payment_choice_at : null,
            'cash'             => $this->cashInfo(),
            'last_attempt'     => $last ? $this->settlement->present($last) : null,
            'payer'            => $this->payerDefaults($user),
            'gateway'          => $this->gatewayInfo(),
        ]);
    }

    /**
     * POST promoter-payment/initiate — create the hosted payment page for the
     * user's open request and hand back the URL for the app to open.
     */
    public function initiate(Request $request)
    {
        if (!$this->gateway->isConfigured()) {
            return $this->fail('Online payment is not available right now. Please contact support.');
        }

        $validator = Validator::make($request->all(), [
            'return_origin' => 'required|url|max:255',
            // How much of the balance to pay now (online part payment).
            // Omitted = the whole balance.
            'amount'        => 'nullable|numeric|min:1',
            // Prefilled from the profile; the app lets the user correct them
            // because the gateway rejects a request with any of them missing.
            'name'          => 'nullable|string|max:100',
            'email'         => 'nullable|email|max:150',
            'phone'         => 'nullable|digits:10',
            'city'          => 'nullable|string|max:100',
            'state'         => 'nullable|string|max:100',
            'zip_code'      => 'nullable|digits:6',
        ]);
        if ($validator->fails()) {
            return response()->json(['errors' => $validator->errors()], 422);
        }

        $origin = $this->allowedOrigin((string) $request->return_origin);
        if (!$origin) {
            return $this->fail('This app address is not allowed as a return address.');
        }

        $user = User::find(Auth::id());
        $promoter = $this->latestRequest((int) $user->id);
        if (!$promoter) {
            return $this->fail('You have no upgrade request waiting for payment.');
        }

        // Paid first: a paid request has already been issued its pin, so the
        // status check below would otherwise answer with something vaguer.
        if ($this->pins->isPaid((int) $promoter->id)) {
            return $this->fail('This upgrade has already been paid for.');
        }

        if ((int) $promoter->status !== UserPromoter::PIN_STATUS_PENDING) {
            return $this->fail('This request is no longer waiting for payment.');
        }

        if ((int) $user->promoter_status !== User::PROMOTER_STATUS_ACCEPTED_TERM) {
            return $this->fail('Please accept the Terms & Conditions before paying.');
        }

        // One mode per pack: a promoter who chose cash pays all of it in cash.
        if ($promoter->payment_choice === UserPromoter::PAYMENT_CHOICE_CASH) {
            return $this->fail('You chose to pay in cash. Switch to online payment first to pay online.');
        }

        $price = ProductPrice::forLevel($promoter->level);
        $due = $this->pins->amountDue($promoter);
        if (!$price || $due === null) {
            return $this->fail('The price for this plan is not set up yet. Please contact support.');
        }

        // Payer details: profile first, the app's corrections on top. Built
        // and validated here so a missing profile field fails with a message
        // the user can act on, rather than as a gateway error.
        $payer = array_merge($this->payerDefaults($user), array_filter([
            'name'     => $request->input('name'),
            'email'    => $request->input('email'),
            'phone'    => $request->input('phone'),
            'city'     => $request->input('city'),
            'state'    => $request->input('state'),
            'zip_code' => $request->input('zip_code'),
        ], fn ($v) => $v !== null && $v !== ''));

        $payerCheck = Validator::make($payer, [
            'name'     => 'required|string|max:100',
            'email'    => 'required|email|max:150',
            'phone'    => 'required|digits:10',
            'city'     => 'required|string|max:100',
            'zip_code' => 'required|digits:6',
        ], [], [
            'name'     => 'name',
            'email'    => 'email address',
            'phone'    => 'mobile number',
            'city'     => 'city',
            'zip_code' => 'pincode',
        ]);
        if ($payerCheck->fails()) {
            return response()->json([
                'success' => false,
                'message' => 'Please complete these details before paying: '
                    . implode(' ', $payerCheck->errors()->all()),
                'errors'  => $payerCheck->errors(),
            ], 422);
        }

        // Checked and created under a lock on the request, so two taps on Pay
        // (or two devices) cannot both start a payment for the same balance
        // and overpay the pack.
        $started = DB::transaction(function () use ($promoter, $request, $user, $origin, $due) {
            $promoter = UserPromoter::whereKey($promoter->id)->lockForUpdate()->first();
            if (!$promoter || (int) $promoter->status !== UserPromoter::PIN_STATUS_PENDING) {
                return 'This request is no longer waiting for payment.';
            }
            if ($promoter->payment_choice === UserPromoter::PAYMENT_CHOICE_CASH) {
                return 'You chose to pay in cash. Switch to online payment first to pay online.';
            }

            // How much to charge now: the client picks a part of the balance;
            // the server decides whether it fits. Money that may still land
            // from an attempt in progress counts as taken, so the pack cannot
            // be overpaid.
            $balance = $this->pins->balance($promoter);
            $inFlight = $this->pins->inFlightAmount((int) $promoter->id);
            $open = round($balance - $inFlight, 2);
            if ($open <= 0) {
                return 'A payment of Rs. ' . number_format($inFlight, 2) . ' is still being processed. Please wait a few minutes, or check it in My Payments History.';
            }
            $amount = $request->filled('amount') ? round((float) $request->input('amount'), 2) : $open;
            if ($amount - $open > 0.009) {
                return 'You can pay at most Rs. ' . number_format($open, 2) . ' (the balance' . ($inFlight > 0 ? ' not already in progress' : '') . ').';
            }
            $minPart = min($this->minPart(), $open);
            if ($amount + 0.009 < $minPart) {
                return 'The smallest part you can pay is Rs. ' . number_format($minPart, 2) . '.';
            }

            // Paying online locks the pack to online and fixes its target amount.
            $this->pins->lockAmountDue($promoter, $due);
            if ($promoter->payment_choice !== UserPromoter::PAYMENT_CHOICE_ONLINE) {
                $promoter->payment_choice = UserPromoter::PAYMENT_CHOICE_ONLINE;
                $promoter->payment_choice_at = now();
                $promoter->save();
            }

            $payment = PromoterPayment::create([
                'user_id'          => $user->id,
                'user_promoter_id' => $promoter->id,
                'level'            => (int) $promoter->level,
                'order_id'         => PromoterPayment::newOrderId(),
                'amount'           => $amount,
                'currency'         => 'INR',
                'mode'             => $this->gateway->mode(),
                'status'           => PromoterPayment::STATUS_INITIATED,
                'redirect_to'      => $origin,
                'created_by'       => $user->id,
                'updated_by'       => $user->id,
            ]);

            return [$payment, $balance, $amount];
        });
        if (is_string($started)) {
            return $this->fail($started);
        }
        [$payment, $balance, $amount] = $started;

        $params = [
            'order_id'    => $payment->order_id,
            'mode'        => $payment->mode,
            'amount'      => number_format((float) $payment->amount, 2, '.', ''),
            'currency'    => 'INR',
            'description' => $price->product_name . ' - ' . ProductPrice::levelLabel($promoter->level)
                . ($amount + 0.009 < $balance ? ' (part payment)' : ''),
            'name'        => $payer['name'],
            'email'       => $payer['email'],
            'phone'       => $payer['phone'],
            'city'        => $payer['city'],
            'state'       => $payer['state'] ?: null,
            'zip_code'    => $payer['zip_code'],
            'country'     => 'IND',
            'udf1'        => 'promoter-plan',
            'udf2'        => (string) $promoter->id,
            // Only the methods that work on our account (null = all).
            'payment_options' => $this->paymentOptions(),
            'return_url'  => $this->settlement->returnUrl($request),
        ];
        $payment->update(['request_payload' => array_filter($params, fn ($v) => $v !== null && $v !== '')]);

        try {
            $page = $this->gateway->createPaymentUrl($params);
        } catch (Throwable $e) {
            $payment->update([
                'status'           => PromoterPayment::STATUS_FAILED,
                'response_message' => 'INIT-FAILED',
                'error_desc'       => mb_substr($e->getMessage(), 0, 500),
            ]);
            Log::warning('Promoter plan payment init failed', [
                'order_id' => $payment->order_id,
                'error'    => $e->getMessage(),
            ]);
            return $this->fail('Could not start the payment: ' . $e->getMessage());
        }

        $payment->update([
            'gateway_uuid'   => $page['uuid'],
            'payment_url'    => $page['url'],
            'url_expires_at' => $page['expiry_datetime'],
        ]);

        return $this->ok([
            'order_id'        => $payment->order_id,
            'payment_url'     => $page['url'],
            'amount'          => (float) $payment->amount,
            'balance_after'   => max(0.0, round($balance - $amount, 2)),
            'expiry_datetime' => $page['expiry_datetime'],
        ], 'Payment page created');
    }

    /**
     * GET promoter-payment/status/{orderId} — what happened to one attempt.
     * Called when the app comes back from the gateway; re-checks with the
     * gateway while the row is still open, so a result that never reached us
     * is picked up here.
     */
    public function status(string $orderId)
    {
        $payment = PromoterPayment::where('order_id', $orderId)
            ->where('user_id', Auth::id())
            ->where('is_deleted', 0)
            ->first();

        if (!$payment) {
            return $this->fail('Payment not found.', 404);
        }

        $lookupError = null;
        if (!$payment->isFinal()) {
            [$payment, , $lookupError] = $this->settlement->reconcile($payment);
        }

        $promoter = $payment->user_promoter_id ? UserPromoter::find($payment->user_promoter_id) : null;

        return $this->ok([
            'payment'       => $this->settlement->present($payment),
            'gateway_error' => $lookupError,
            'request'       => $promoter ? [
                'id'     => (int) $promoter->id,
                'status' => (int) $promoter->status,
                // The pin itself is never returned here — the user reads it on
                // their pin screen, which is also where they activate it.
                'pin_ready' => (int) $promoter->status === UserPromoter::PIN_STATUS_APPROVED,
                'amount_due'  => $this->pins->amountDue($promoter),
                'paid_amount' => $this->pins->paidTotal((int) $promoter->id),
                'balance'     => $this->pins->balance($promoter),
            ] : null,
        ]);
    }

    /**
     * POST promoter-payment/offline — admin records a payment collected
     * outside the gateway (cash, UPI to the company account, bank transfer),
     * which unblocks Generate Pin for that request.
     *
     * Unlike an online payment this does NOT issue the pin by itself: the
     * admin recording the money and the admin issuing the pin stay two
     * deliberate actions.
     */
    public function recordOffline(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'user_promoter_id' => 'required|integer|exists:user_promoters,id',
            // Optional: the server charges the plan price. When sent it must
            // match — there are no part payments, and no mixing of modes.
            'amount'           => 'nullable|numeric',
            'payment_mode'     => 'required|string|in:' . implode(',', self::OFFLINE_MODES),
            'reference'        => 'nullable|string|max:64',
            'note'             => 'nullable|string|max:255',
        ]);
        if ($validator->fails()) {
            return response()->json(['errors' => $validator->errors()], 422);
        }

        $promoter = UserPromoter::where('id', $request->user_promoter_id)
            ->where('is_deleted', 0)
            ->first();
        if (!$promoter) {
            return $this->fail('Pin request not found.');
        }

        if ((int) $promoter->status !== UserPromoter::PIN_STATUS_PENDING) {
            return $this->fail('This request is no longer waiting for payment.');
        }

        if ($this->pins->isPaid((int) $promoter->id)) {
            return $this->fail('This request is already paid.');
        }

        // Cash/offline is one full payment. A pack the promoter has started
        // paying online in parts is finished online.
        if ($this->pins->hasAnyPayment((int) $promoter->id)) {
            return $this->fail('The promoter is paying this pack online in parts (Rs. '
                . number_format($this->pins->paidTotal((int) $promoter->id), 2)
                . ' paid). The balance must also be paid online.');
        }

        if ($promoter->payment_choice === UserPromoter::PAYMENT_CHOICE_CASH
            && strtoupper((string) $request->payment_mode) !== 'CASH') {
            return $this->fail('The promoter chose to pay in cash. Record it as Cash.');
        }

        // Full payment in ONE mode: the whole plan price in cash, or the whole
        // price by bank/UPI/cheque. Never a part, never a split.
        $planAmount = $this->pins->amountDue($promoter);
        if ($planAmount === null) {
            return $this->fail('No total pack price is set for this level in Product Prices.');
        }
        if ($request->filled('amount') && abs((float) $request->amount - $planAmount) > 0.009) {
            return $this->fail('Only the full plan price of Rs. ' . number_format($planAmount, 2) . ' can be recorded. Part payments are not accepted.');
        }

        $adminId = Auth::id();

        // Re-checked and recorded under a lock on the request, so a double
        // click (or two admins at once) cannot record the money twice.
        $payment = DB::transaction(function () use ($promoter, $request, $planAmount, $adminId) {
        $promoter = UserPromoter::whereKey($promoter->id)->lockForUpdate()->first();
        if (!$promoter || (int) $promoter->status !== UserPromoter::PIN_STATUS_PENDING) {
            return 'This request is no longer waiting for payment.';
        }
        if ($this->pins->hasAnyPayment((int) $promoter->id)) {
            return 'This request already has a payment recorded.';
        }

        // The promoter may be paying online right now. Recording cash on top
        // would charge them twice.
        $onlineInProgress = PromoterPayment::where('user_promoter_id', $promoter->id)
            ->where('status', PromoterPayment::STATUS_INITIATED)
            ->where('is_deleted', 0)
            ->where('created_at', '>=', now()->subMinutes(30))
            ->exists();
        if ($onlineInProgress) {
            return 'The promoter started an online payment in the last 30 minutes. Wait for it to finish before recording an offline payment.';
        }

        $this->pins->lockAmountDue($promoter, $planAmount);
        return PromoterPayment::create([
            'user_id'          => $promoter->user_id,
            'user_promoter_id' => $promoter->id,
            'level'            => (int) $promoter->level,
            'order_id'         => PromoterPayment::newOrderId(),
            'amount'           => $planAmount,
            'currency'         => 'INR',
            'mode'             => $this->gateway->mode(),
            'status'           => PromoterPayment::STATUS_SUCCESS,
            'transaction_id'   => $request->reference ?: null,
            'payment_mode'     => strtoupper($request->payment_mode),
            'payment_channel'  => 'OFFLINE',
            'settled_via'      => 'offline',
            'offline_note'     => $request->note ?: null,
            'paid_at'          => now(),
            'created_by'       => $adminId,
            'updated_by'       => $adminId,
        ]);
        });
        if (is_string($payment)) {
            return $this->fail($payment);
        }

        Log::info('Offline plan payment recorded', [
            'user_promoter_id' => $promoter->id,
            'amount'           => $payment->amount,
            'by'               => $adminId,
        ]);

        return $this->ok([
            'payment' => $this->settlement->present($payment),
        ], 'Offline payment recorded. You can now generate the pin.');
    }

    /**
     * POST promoter-payment/choose — the promoter picks how to pay for the
     * pack: ONLINE (UPI / card / net banking) or CASH (the full amount at the
     * office, which an admin then confirms). Can be changed until money comes
     * in; once any online part is paid the rest must be online too.
     */
    public function choose(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'method' => 'required|string|in:ONLINE,CASH',
        ]);
        if ($validator->fails()) {
            return response()->json(['errors' => $validator->errors()], 422);
        }

        $user = User::find(Auth::id());
        $promoter = $this->latestRequest((int) $user->id);
        if (!$promoter || (int) $promoter->status !== UserPromoter::PIN_STATUS_PENDING) {
            return $this->fail('You have no product pack waiting for payment.');
        }
        if ((int) $user->promoter_status !== User::PROMOTER_STATUS_ACCEPTED_TERM) {
            return $this->fail('Please accept the Terms & Conditions first.');
        }
        if ($this->pins->isPaid((int) $promoter->id)) {
            return $this->fail('This product pack is already paid.');
        }

        $method = strtoupper((string) $request->input('method'));
        if ($method === UserPromoter::PAYMENT_CHOICE_CASH && $this->pins->hasAnyPayment((int) $promoter->id)) {
            return $this->fail('You have already paid part of this pack online. Please pay the balance online too.');
        }
        if ($method === UserPromoter::PAYMENT_CHOICE_CASH) {
            // An online payment may still be completing — don't let the same
            // pack be paid twice, once online and once in cash.
            $onlineInProgress = PromoterPayment::where('user_promoter_id', $promoter->id)
                ->where('status', PromoterPayment::STATUS_INITIATED)
                ->where('is_deleted', 0)
                ->where('created_at', '>=', now()->subMinutes(30))
                ->exists();
            if ($onlineInProgress) {
                return $this->fail('Your online payment is still being processed. Please wait a few minutes before choosing cash.');
            }
        }

        $promoter->payment_choice = $method;
        $promoter->payment_choice_at = now();
        $promoter->save();

        return $this->ok([
            'payment_choice' => $method,
        ], $method === UserPromoter::PAYMENT_CHOICE_CASH
            ? 'Cash payment request submitted. Pay the full amount at our office; our team will confirm it.'
            : 'Switched to online payment.');
    }

    /** Where and how to pay in cash — the company's contact details. */
    private function cashInfo(): array
    {
        return [
            'company' => PolicyPage::COMPANY_NAME,
            'address' => PolicyPage::COMPANY_ADDRESS,
            'phone'   => PolicyPage::COMPANY_PHONE,
            'hours'   => PolicyPage::COMPANY_HOURS,
        ];
    }

    /**
     * GET promoter-payment/history — every product pack payment of the
     * logged-in promoter, newest first: online attempts (including failed
     * and abandoned ones), offline collections, and refunds.
     */
    public function history()
    {
        $userId = (int) Auth::id();

        $payments = PromoterPayment::where('user_id', $userId)
            ->where('is_deleted', 0)
            ->orderByDesc('id')
            ->limit(200)
            ->get();

        $products = ProductPrice::whereIn('level', $payments->pluck('level')->unique()->all())
            ->where('is_deleted', 0)
            ->get()
            ->keyBy('level');

        $rows = $payments->map(function (PromoterPayment $p) use ($products) {
            $row = $this->settlement->present($p);
            $row['product_name'] = $products[$p->level]->product_name ?? null;
            // An online attempt with no result after 30 minutes was abandoned
            // on the payment page — say so instead of "processing" forever.
            $row['display_status'] = (int) $p->status === PromoterPayment::STATUS_INITIATED
                && $p->created_at && $p->created_at->lt(now()->subMinutes(30))
                ? 'not_completed'
                : $row['status_label'];
            return $row;
        })->values();

        $sum = fn (int $status) => (float) $payments->where('status', $status)->sum('amount');

        return $this->ok([
            'payments' => $rows,
            'totals'   => [
                'paid'     => $sum(PromoterPayment::STATUS_SUCCESS) + $sum(PromoterPayment::STATUS_REFUNDED),
                'refunded' => $sum(PromoterPayment::STATUS_REFUNDED),
            ],
        ]);
    }

    /**
     * POST promoter-payment/refund (admin) — refund a paid request before its
     * pin is activated. Full amount, in the same mode it was paid; the pin is
     * voided and the promoter returns to their previous level.
     *
     * Online payments are refunded through the Omniware Refund API (back to
     * the card/UPI/bank they came from). With manual=true a refund already
     * made in the Omniware dashboard is recorded instead.
     */
    public function refund(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'user_promoter_id' => 'required|integer',
            // Set = refund only this one online part; omitted = the whole pack.
            'order_id'         => 'nullable|string|max:30',
            // true = the refund was already made in the Omniware dashboard;
            // just record it (needs its reference). Otherwise online
            // payments are refunded through the Omniware Refund API.
            'manual'           => 'nullable|boolean',
            'reference'        => 'nullable|string|max:64',
            'note'             => 'nullable|string|max:255',
        ]);
        if ($validator->fails()) {
            return response()->json(['errors' => $validator->errors()], 422);
        }

        $promoter = UserPromoter::where('id', $request->user_promoter_id)->where('is_deleted', 0)->first();
        if (!$promoter) {
            return $this->fail('Pin request not found.');
        }

        $adminId = Auth::id();
        $onePart = $request->filled('order_id');
        $manual = $request->boolean('manual');
        $result = $onePart
            ? $this->pins->refundPart($promoter, (string) $request->order_id, $request->reference, $request->note, $adminId, $manual)
            : $this->pins->refund($promoter, $request->reference, $request->note, $adminId, $manual);
        if (is_string($result)) {
            return $this->fail($result);
        }

        Log::info($onePart ? 'Plan payment part refunded' : 'Plan payment refunded', [
            'user_promoter_id' => $promoter->id,
            'order_id'         => $result->order_id,
            'amount'           => $result->amount,
            'refund_mode'      => $result->refund_mode,
            'by'               => $adminId,
        ]);

        return $this->ok([
            'payment' => $this->settlement->present($result),
        ], $onePart
            ? 'Refund of this part recorded.'
            : 'Refund recorded. The pin has been cancelled.');
    }

    /**
     * POST promoter-payment/refund-status (admin) — ask Omniware how a
     * gateway refund is going ("Customer Refunded" once the money is back)
     * and store it.
     */
    public function refundStatus(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'order_id' => 'required|string|max:30',
        ]);
        if ($validator->fails()) {
            return response()->json(['errors' => $validator->errors()], 422);
        }

        $payment = PromoterPayment::where('order_id', $request->order_id)->where('is_deleted', 0)->first();
        if (!$payment) {
            return $this->fail('Payment not found.', 404);
        }

        $result = $this->pins->refreshRefundStatus($payment);
        if (is_string($result)) {
            return $this->fail($result);
        }

        return $this->ok(['payment' => $this->settlement->present($result)], 'Refund status: ' . ($result->refund_status ?: 'not reported yet'));
    }

    /**
     * POST promoter-payment/recheck (admin) — ask Omniware about a payment
     * still pending and record the real result (a success issues the pin).
     */
    public function recheck(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'order_id' => 'required|string|max:30',
        ]);
        if ($validator->fails()) {
            return response()->json(['errors' => $validator->errors()], 422);
        }

        $payment = PromoterPayment::where('order_id', $request->order_id)->where('is_deleted', 0)->first();
        if (!$payment) {
            return $this->fail('Payment not found.', 404);
        }
        if ($payment->isFinal()) {
            return $this->ok(['payment' => $this->settlement->present($payment)],
                'This payment is already ' . (PromoterPayment::STATUS_LABELS[(int) $payment->status] ?? 'final') . '.');
        }
        if (!$this->gateway->isConfigured()) {
            return $this->fail('Online payment is not configured on this server.');
        }

        [$payment, $rows, $error] = $this->settlement->reconcile($payment, 15);
        if ($error !== null) {
            return $this->fail('Could not check with Omniware: ' . $error);
        }

        $message = $payment->isFinal()
            ? 'Omniware says: ' . (PromoterPayment::STATUS_LABELS[(int) $payment->status] ?? 'updated') . '.'
            : ($rows ? 'Omniware still shows this payment as pending.' : 'Omniware has no payment for this order — the promoter did not complete it.');

        return $this->ok(['payment' => $this->settlement->present($payment)], $message);
    }

    // ---------------------------------------------------------------------

    /** Re-check this request's newest pending attempt (see summary()). */
    private function recheckOpenAttempt(int $userPromoterId): void
    {
        if (!$this->gateway->isConfigured() || Cache::has(PaymentSettlement::RECHECK_BLOCKED_KEY)) {
            return;
        }
        $open = PromoterPayment::where('user_promoter_id', $userPromoterId)
            ->where('status', PromoterPayment::STATUS_INITIATED)
            ->where('is_deleted', 0)
            ->where('created_at', '<=', now()->subSeconds(30))
            ->where('created_at', '>=', now()->subHours(48))
            ->orderByDesc('id')
            ->first();
        if ($open && Cache::add('payment_recheck:' . $open->order_id, 1, 60)) {
            $this->settlement->reconcile($open, 6);
        }
    }

    // ---------------------------------------------------------------------

    /**
     * The user's current upgrade request, whatever state it is in.
     *
     * Deliberately not filtered to PENDING: a paid request has already been
     * issued its pin and left PENDING, and the caller still needs it in hand
     * to say "already paid" rather than "no request".
     */
    private function latestRequest(int $userId): ?UserPromoter
    {
        return UserPromoter::where('user_id', $userId)
            ->where('is_deleted', 0)
            ->orderByDesc('id')
            ->first();
    }

    private function payerDefaults(User $user): array
    {
        return [
            'name'     => trim(($user->first_name ?? '') . ' ' . ($user->last_name ?? '')) ?: (string) $user->username,
            'email'    => (string) $user->email,
            'phone'    => (string) $user->mobile,
            'city'     => (string) ($user->city ?: $user->district),
            'state'    => (string) $user->state,
            'zip_code' => (string) $user->pin_code,
        ];
    }

    private function gatewayInfo(): array
    {
        return [
            'configured' => $this->gateway->isConfigured(),
            'mode'       => $this->gateway->mode(),
        ];
    }

    /**
     * Scheme+host(+port) of $url when its host is one of ours, else null.
     * The gateway sends the browser back to this origin, so it may never be
     * an address an attacker chose.
     */
    private function allowedOrigin(string $url): ?string
    {
        $parts = parse_url($url);
        $host = strtolower($parts['host'] ?? '');
        $scheme = strtolower($parts['scheme'] ?? '');
        if ($host === '' || !in_array($scheme, ['http', 'https'], true)) {
            return null;
        }

        $allowed = array_filter(array_map('trim', explode(',', (string) config('services.omniware.admin_hosts'))));
        foreach ($allowed as $suffix) {
            $suffix = strtolower(ltrim($suffix, '.'));
            if ($host === $suffix || str_ends_with($host, '.' . $suffix)) {
                return $scheme . '://' . $host . (isset($parts['port']) ? ':' . $parts['port'] : '');
            }
        }
        return null;
    }

    private function ok(array $data, string $message = 'OK')
    {
        return response()->json(['success' => true, 'message' => $message, 'data' => $data], 200);
    }

    private function fail(string $message, int $code = 400)
    {
        return response()->json(['success' => false, 'message' => $message], $code);
    }
}
