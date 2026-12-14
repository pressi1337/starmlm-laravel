<?php

namespace App\Http\Controllers\V1\Api;

use App\Http\Controllers\Controller;
use App\Services\OmniwareGateway;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Throwable;

/**
 * Super-admin "Payment Test" page for the Omniware (Federal Bank) gateway.
 *
 * Deliberately stateless — nothing is written to the database. It exists to
 * prove the merchant account, keys, hashing and return flow work before the
 * real payment feature is designed. Every order id starts with "TST".
 *
 * Flow: initiate -> gateway's hosted page -> gateway POSTs the result to
 * testReturn (public) -> hash verified -> browser sent back to the console
 * page with the outcome in the query string.
 */
class PaymentTestController extends Controller
{
    public function __construct(private OmniwareGateway $gateway)
    {
    }

    /** GET payment-test/config — what the page shows about the setup. Never the secrets. */
    public function config(Request $request)
    {
        $cfg = config('services.omniware');
        $key = (string) ($cfg['api_key'] ?? '');
        $salt = (string) ($cfg['salt'] ?? '');

        return $this->json([
            'provider'       => 'Omniware (Federal Bank)',
            'configured'     => $this->gateway->isConfigured(),
            'mode'           => $this->gateway->mode(),
            'api_url'        => $cfg['api_url'] ?? null,
            'api_key_masked' => $key !== '' ? substr($key, 0, 8) . '••••••••' . substr($key, -4) : null,
            'salt_masked'    => $salt !== '' ? '••••••••••••' . substr($salt, -4) : null,
            'return_url'     => $this->returnUrl($request),
            'dashboard_url'  => 'https://mrm.omniware.in',
        ]);
    }

    /** POST payment-test/initiate — create a hosted payment page for a test amount. */
    public function initiate(Request $request)
    {
        if (!$this->gateway->isConfigured()) {
            return $this->json(null, 'Payment gateway is not configured. Set OMNIWARE_API_KEY and OMNIWARE_SALT in .env.', 400);
        }

        $validator = Validator::make($request->all(), [
            'amount'        => 'required|numeric|min:1|max:100000',
            'name'          => 'required|string|max:100',
            'email'         => 'required|email|max:150',
            'phone'         => 'required|digits:10',
            'city'          => 'required|string|max:100',
            'zip_code'      => 'required|digits:6',
            'description'   => 'nullable|string|max:200',
            'return_origin' => 'required|url|max:255',
        ]);
        if ($validator->fails()) {
            return response()->json(['errors' => $validator->errors()], 422);
        }

        // Only ever send the browser back to one of our own consoles.
        $origin = $this->allowedOrigin((string) $request->return_origin);
        if (!$origin) {
            return $this->json(null, 'This console address is not allowed as a return address (OMNIWARE_ADMIN_HOSTS).', 400);
        }

        $orderId = 'TST' . now()->format('ymdHis') . strtoupper(Str::random(5));

        $params = [
            'order_id'    => $orderId,
            'mode'        => $this->gateway->mode(),
            'amount'      => number_format((float) $request->amount, 2, '.', ''),
            'currency'    => 'INR',
            'description' => $request->description ?: 'Starup payment gateway test',
            'name'        => trim($request->name),
            'email'       => trim($request->email),
            'phone'       => $request->phone,
            'city'        => trim($request->city),
            'zip_code'    => $request->zip_code,
            'country'     => 'IND',
            'udf1'        => 'payment-test',
            'udf2'        => (string) Auth::id(),
            // Echoed back in the gateway response (which is hash-signed), so
            // the return endpoint knows which console to send the browser to.
            'udf5'        => $origin,
            'return_url'  => $this->returnUrl($request),
        ];

        try {
            $page = $this->gateway->createPaymentUrl($params);
        } catch (Throwable $e) {
            Log::warning('Omniware test payment init failed', ['order_id' => $orderId, 'error' => $e->getMessage()]);
            return $this->json(['order_id' => $orderId], 'Gateway rejected the request: ' . $e->getMessage(), 400);
        }

        return $this->json([
            'order_id'        => $orderId,
            'mode'            => $params['mode'],
            'payment_url'     => $page['url'],
            'expiry_datetime' => $page['expiry_datetime'],
        ], 'Payment page created');
    }

    /**
     * GET payment-test/status/{orderId} — ask the gateway directly.
     * Omniware only answers this from a whitelisted server IP.
     */
    public function status(string $orderId)
    {
        try {
            $rows = $this->gateway->fetchStatus($orderId);
        } catch (Throwable $e) {
            return $this->json(['order_id' => $orderId], 'Status lookup failed: ' . $e->getMessage(), 400);
        }

        return $this->json([
            'order_id'     => $orderId,
            'found'        => !empty($rows),
            'transactions' => array_map(fn ($r) => $this->summary($r, null), $rows),
        ]);
    }

    /**
     * POST payments/omniware/test-return — PUBLIC. The gateway posts the
     * result here through the payer's browser. The response hash, signed with
     * our SALT, is the only thing that makes it trustworthy.
     */
    public function testReturn(Request $request)
    {
        $data = $request->except(['_token']);
        $verified = $this->gateway->verify($data);
        $orderId = (string) ($data['order_id'] ?? '');

        if (!$verified) {
            Log::warning('Omniware test return hash mismatch', ['order_id' => $orderId]);
        }

        $result = $this->summary($data, $verified);
        $origin = $verified ? $this->allowedOrigin((string) ($data['udf5'] ?? '')) : null;
        $origin = $origin ?: $this->allowedOrigin((string) config('services.omniware.test_return_fallback', ''));

        if ($origin) {
            return redirect()->away(rtrim($origin, '/') . '/portal/admin/payment-test?' . http_build_query($result));
        }

        return response()->json($result);
    }

    /** The fields worth showing for one gateway transaction. */
    private function summary(array $r, ?bool $verified): array
    {
        $code = isset($r['response_code']) ? (int) $r['response_code'] : null;

        return array_filter([
            'order_id'         => $r['order_id'] ?? null,
            'result'           => $verified === false ? 'unverified' : ($code === 0 ? 'success' : ($code === null ? 'unknown' : 'failed')),
            'verified'         => $verified === null ? null : ($verified ? '1' : '0'),
            'response_code'    => $r['response_code'] ?? null,
            'response_message' => $r['response_message'] ?? null,
            'error_desc'       => $r['error_desc'] ?? null,
            'transaction_id'   => $r['transaction_id'] ?? null,
            'amount'           => $r['amount'] ?? null,
            'payment_mode'     => $r['payment_mode'] ?? null,
            'payment_channel'  => $r['payment_channel'] ?? null,
            'payment_datetime' => $r['payment_datetime'] ?? null,
            'mode'             => $r['mode'] ?? null,
        ], fn ($v) => $v !== null && $v !== '');
    }

    /** Where the gateway posts the result: this API's public origin. */
    private function returnUrl(Request $request): string
    {
        $base = (string) config('services.omniware.callback_base_url') ?: $request->getSchemeAndHttpHost();
        return rtrim($base, '/') . '/api/v1/payments/omniware/test-return';
    }

    /** scheme://host[:port] if its host is one of OMNIWARE_ADMIN_HOSTS, else null. */
    private function allowedOrigin(string $url): ?string
    {
        $parts = parse_url(trim($url));
        $host = strtolower($parts['host'] ?? '');
        $scheme = strtolower($parts['scheme'] ?? '');
        if ($host === '' || !in_array($scheme, ['http', 'https'], true)) {
            return null;
        }

        $allowed = array_filter(array_map('trim', explode(',', (string) config('services.omniware.admin_hosts', ''))));
        foreach ($allowed as $suffix) {
            $suffix = strtolower($suffix);
            if ($host === $suffix || str_ends_with($host, '.' . $suffix)) {
                return $scheme . '://' . $host . (isset($parts['port']) ? ':' . $parts['port'] : '');
            }
        }
        return null;
    }

    private function json($data, string $message = 'OK', int $status = 200)
    {
        return response()->json([
            'success' => $status < 400,
            'message' => $message,
            'data'    => $data,
        ], $status);
    }
}
