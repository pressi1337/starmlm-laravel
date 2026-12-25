<?php

namespace App\Http\Controllers\V1\Api;

use App\Http\Controllers\Controller;
use App\Models\Partner;
use App\Models\User;
use App\Rules\MobileNumber;
use App\Services\LinkIdempotency;
use App\Services\Money;
use App\Services\PartnerWallet;
use App\Services\PartnerWalletException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Validator;

/**
 * Endpoints the Starpoint link hub calls (contract §4), behind
 * `link.signature` (HMAC, key id `hub`). No JWT: the signature is the
 * credential.
 *
 *   GET  link/members/{mobile}              -> {data:{is_member}} and nothing else
 *   POST link/partner-purchases             -> recorded | not_member | 409 duplicate | 422 insufficient_balance
 *   POST link/partner-purchases/reversals   -> reversed | 409 duplicate | 422 not_found
 *
 * Both POSTs are idempotent on event_id (LinkIdempotency).
 */
class LinkController extends Controller
{
    public function __construct(private PartnerWallet $wallet, private LinkIdempotency $idempotency)
    {
    }

    /** GET link/members/{mobile} — never returns a name, id or any PII. */
    public function member(string $mobile)
    {
        $ten = $this->tenDigits($mobile);
        if ($ten === null) {
            return $this->invalid(['mobile' => ['Mobile number must be exactly 10 digits.']]);
        }

        return response()->json(['success' => true, 'data' => ['is_member' => $this->memberId($ten) !== null]], 200);
    }

    /** POST link/partner-purchases */
    public function purchase(Request $request)
    {
        return $this->idempotency->run($request, function () use ($request): JsonResponse {
            $validator = Validator::make($request->all(), [
                'event_id'       => 'required|uuid',
                'event_type'     => 'required|in:partner_purchase.created',
                'source'         => 'required|string|max:50',
                'order_number'   => 'required|string|max:50',
                'invoice_number' => 'nullable|string|max:50',
                'mobile'         => 'required|string|max:20',
                'bill_amount'    => ['required', $this->moneyRule()],
                'purchased_at'   => 'required|date',
                'item_count'     => 'nullable|integer|min:0',
                'items'          => 'nullable|array',
            ]);
            if ($validator->fails()) {
                return $this->invalid($validator->errors()->toArray());
            }

            $partner = Partner::forLinkSource((string) $request->input('source'));
            if (!$partner) {
                return $this->refuse('partner_not_found', 'No active auto partner is linked to source ' . $request->input('source'));
            }

            $ten = $this->tenDigits((string) $request->input('mobile'));
            if ($ten === null) {
                return $this->invalid(['mobile' => ['Mobile number must be exactly 10 digits.']]);
            }
            $userId = $this->memberId($ten);
            if ($userId === null) {
                return response()->json(['success' => true, 'data' => ['outcome' => 'not_member']], 200);
            }

            try {
                $data = $this->wallet->recordLinkPurchase((int) $partner->id, $userId, [
                    'event_id'       => (string) $request->input('event_id'),
                    'order_number'   => (string) $request->input('order_number'),
                    'invoice_number' => $request->input('invoice_number'),
                    'bill_amount'    => Money::of(Money::raw($request->input('bill_amount'))),
                    'purchased_at'   => (string) $request->input('purchased_at'),
                    'item_count'     => $request->input('item_count'),
                    'items'          => (array) $request->input('items', []),
                ]);

                return response()->json(['success' => true, 'data' => $data], 201);
            } catch (PartnerWalletException $e) {
                return response()->json($e->body(), $e->httpStatus);
            } catch (\Throwable $e) {
                Log::error('Link purchase failed', ['order_number' => $request->input('order_number'), 'error' => $e->getMessage()]);
                return response()->json(['success' => false, 'code' => 'server_error', 'message' => 'Something went wrong'], 500);
            }
        });
    }

    /** POST link/partner-purchases/reversals */
    public function reversal(Request $request)
    {
        return $this->idempotency->run($request, function () use ($request): JsonResponse {
            $validator = Validator::make($request->all(), [
                'event_id'        => 'required|uuid',
                'event_type'      => 'required|in:partner_purchase.reversed',
                'source'          => 'required|string|max:50',
                'order_number'    => 'required|string|max:50',
                'return_number'   => 'required|string|max:50',
                'mobile'          => 'nullable|string|max:20',
                'reversed_amount' => ['required', $this->moneyRule()],
                'reversed_at'     => 'nullable|date',
            ]);
            if ($validator->fails()) {
                return $this->invalid($validator->errors()->toArray());
            }

            $partner = Partner::forLinkSource((string) $request->input('source'));
            if (!$partner) {
                return $this->refuse('partner_not_found', 'No active auto partner is linked to source ' . $request->input('source'));
            }

            try {
                $data = $this->wallet->reverseLinkPurchase((int) $partner->id, [
                    'order_number'    => (string) $request->input('order_number'),
                    'return_number'   => (string) $request->input('return_number'),
                    'reversed_amount' => Money::of(Money::raw($request->input('reversed_amount'))),
                ]);

                return response()->json(['success' => true, 'data' => $data], 200);
            } catch (PartnerWalletException $e) {
                return response()->json($e->body(), $e->httpStatus);
            } catch (\Throwable $e) {
                Log::error('Link reversal failed', ['order_number' => $request->input('order_number'), 'error' => $e->getMessage()]);
                return response()->json(['success' => false, 'code' => 'server_error', 'message' => 'Something went wrong'], 500);
            }
        });
    }

    // ---------------------------------------------------------------------

    /** Positive, at most 2 decimals; a string per the contract (numbers tolerated). */
    private function moneyRule(): \Closure
    {
        return function ($attribute, $value, $fail) {
            if (!Money::isValidAmount($value)) {
                $fail('The ' . $attribute . ' must be a positive amount with at most 2 decimals.');
            }
        };
    }

    /** Normalise, then keep the last 10 digits (contract: matched on the last 10). */
    private function tenDigits(string $mobile): ?string
    {
        // Letters are never stripped (see MobileNumber): anything that is not
        // all digits after normalising is refused, not coerced.
        $digits = (string) (MobileNumber::normalize($mobile) ?? '');
        if (preg_match('/^\d{10,15}$/', $digits) !== 1) {
            return null;
        }

        return substr($digits, -10);
    }

    /** An active member: role 2, is_active 1, is_deleted 0, mobile's last 10 digits. */
    private function memberId(string $ten): ?int
    {
        $id = User::where('role', User::ROLE_USER)
            ->where('is_active', 1)
            ->where('is_deleted', 0)
            ->where(fn ($q) => $q->where('mobile', $ten)->orWhere('mobile', 'like', '%' . $ten))
            ->orderBy('id')
            ->value('id');

        return $id === null ? null : (int) $id;
    }

    private function invalid(array $errors): JsonResponse
    {
        return response()->json([
            'success' => false,
            'code'    => 'validation',
            'message' => 'The request is invalid',
            'errors'  => $errors,
        ], 422);
    }

    private function refuse(string $code, string $message): JsonResponse
    {
        return response()->json(['success' => false, 'code' => $code, 'message' => $message], 422);
    }
}
