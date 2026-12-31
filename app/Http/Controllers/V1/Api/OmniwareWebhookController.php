<?php

namespace App\Http\Controllers\V1\Api;

use App\Http\Controllers\Controller;
use App\Models\PromoterPayment;
use App\Services\OmniwareGateway;
use App\Services\PaymentSettlement;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;

/**
 * Endpoints the Omniware gateway itself calls for promoter plan payments.
 * Public routes: the response hash, signed with our SALT, is the credential,
 * and nothing is recorded unless it verifies.
 */
class OmniwareWebhookController extends Controller
{
    public function __construct(
        private OmniwareGateway $gateway,
        private PaymentSettlement $settlement,
    ) {
    }

    /**
     * POST payments/omniware/return — the gateway posts the result here via
     * the payer's browser; we settle it and send the browser back to the
     * app's plan payment screen.
     */
    public function gatewayReturn(Request $request)
    {
        $data = $this->settlement->gatewayPayload($request);
        $orderId = (string) ($data['order_id'] ?? '');
        $payment = $orderId !== '' ? PromoterPayment::where('order_id', $orderId)->first() : null;

        if ($payment) {
            if ($this->gateway->verify($data)) {
                $this->settlement->settle($payment, $data, 'return', true);
            } else {
                // Tampering, or a field hashed differently. Either way don't
                // trust it — ask the gateway directly.
                Log::warning('Omniware return hash mismatch', ['order_id' => $orderId]);
                $payment->update(['hash_verified' => 0]);
                $this->settlement->reconcile($payment);
            }
        } else {
            Log::warning('Omniware return for unknown order', ['order_id' => $orderId]);
        }

        // redirect_to was validated against OMNIWARE_ADMIN_HOSTS when stored.
        if ($payment && $payment->redirect_to) {
            // Back to "Buy Product Pack", where the payment was made.
            return redirect()->away(
                rtrim($payment->redirect_to, '/') . '/portal/user/pin-requests?order_id=' . urlencode($orderId)
            );
        }

        return response('Payment response received. You can close this window.', 200);
    }

    /**
     * POST payments/omniware/callback — server-to-server webhook. Set it as
     * the "Payment Callback URL" in the Omniware dashboard, so a payment is
     * recorded even when the payer closes the app before returning.
     */
    public function gatewayCallback(Request $request)
    {
        $data = $this->settlement->gatewayPayload($request);
        $orderId = (string) ($data['order_id'] ?? '');

        if (!$this->gateway->verify($data)) {
            Log::warning('Omniware callback hash mismatch', ['order_id' => $orderId]);
            return response('INVALID HASH', 400);
        }

        $payment = PromoterPayment::where('order_id', $orderId)->first();
        if (!$payment) {
            // Not one of our orders (e.g. a payment from another system on
            // the same merchant account). Acknowledge so it isn't resent.
            return response('OK', 200);
        }

        $this->settlement->settle($payment, $data, 'callback', true);
        return response('OK', 200);
    }
}
