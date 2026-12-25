<?php

namespace App\Http\Controllers\V1\Api;

use App\Http\Controllers\Controller;
use App\Models\ContinuityPurchase;
use App\Models\Partner;
use App\Models\PartnerWalletTransaction;
use App\Rules\MobileNumber;
use App\Rules\UniqueActive;
use App\Services\Money;
use App\Services\PartnerWallet;
use App\Services\PartnerWalletException;
use App\Services\UploadedFileCleaner;
use App\Traits\PartnerListing;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Validator;

/**
 * Admin Partners master + wallet recharge (super-admin, or a sub-admin with
 * can_partners — route middleware subadmin.permission:partners).
 *
 * wallet_balance is read-only here: it is never accepted from the request.
 * Money reaches a wallet only through recharge(), which goes through
 * PartnerWallet (row lock + immutable ledger line).
 */
class PartnerController extends Controller
{
    use PartnerListing;

    protected array $sortable = ['id', 'partner_code', 'company_name', 'city', 'commission_pct', 'wallet_balance', 'created_at'];

    /** search_param keys honoured besides fromdate/todate (created_at). */
    protected array $filterable = ['mode', 'is_active', 'city', 'state'];

    public function __construct(private PartnerWallet $wallet)
    {
    }

    public function index(Request $request)
    {
        try {
            $params = $this->searchParams($request);
            $query = Partner::where('is_deleted', 0);

            foreach ($this->filterable as $key) {
                $value = $params[$key] ?? null;
                if ($value === null || $value === '') {
                    continue;
                }
                $key === 'is_active' ? $query->where('is_active', (int) $value) : $query->where($key, (string) $value);
            }
            $this->applyDateRange($query, $params, 'created_at');

            $search = trim((string) $request->query('search', ''));
            if ($search !== '') {
                $like = '%' . $search . '%';
                $query->where(function ($q) use ($like) {
                    $q->where('partner_code', 'like', $like)
                        ->orWhere('company_name', 'like', $like)
                        ->orWhere('contact_person', 'like', $like)
                        ->orWhere('mobile', 'like', $like)
                        ->orWhere('username', 'like', $like)
                        ->orWhere('city', 'like', $like);
                });
            }

            [$column, $direction] = $this->sorting($request, $this->sortable);

            return $this->listResponse($query, $request, $column, $direction, fn (Partner $p) => self::presentPartner($p));
        } catch (\Throwable $e) {
            Log::error('Partner index failed', ['error' => $e->getMessage()]);
            return response()->json(['success' => false, 'message' => 'Something went wrong'], 500);
        }
    }

    public function store(Request $request)
    {
        try {
            $this->normalize($request);
            $validator = $this->validator($request, null);
            if ($validator->fails()) {
                return response()->json(['errors' => $validator->errors()], 422);
            }

            $partner = DB::transaction(function () use ($request) {
                $partner = new Partner();
                $this->fill($partner, $request);
                $partner->password = Hash::make((string) $request->input('password'));
                $partner->wallet_balance = '0.00';
                $partner->is_active = $request->has('is_active') ? ((int) $request->input('is_active') ? 1 : 0) : 1;
                $partner->is_deleted = 0;
                $partner->created_by = Auth::id();
                $partner->updated_by = Auth::id();
                $partner->save();
                $partner->partner_code = Partner::codeFor($partner->id);
                $partner->save();

                return $partner;
            });

            return response()->json([
                'success' => true,
                'message' => 'Partner created successfully',
                'data'    => self::presentPartner($partner->fresh()),
                'status'  => 200,
            ], 200);
        } catch (\Throwable $e) {
            Log::error('Partner store failed', ['error' => $e->getMessage()]);
            return response()->json(['success' => false, 'message' => 'Something went wrong'], 500);
        }
    }

    public function show($id)
    {
        $partner = Partner::where('id', $id)->where('is_deleted', 0)->first();
        if (!$partner) {
            return response()->json(['success' => false, 'message' => 'Not found'], 404);
        }

        $data = self::presentPartner($partner);
        $data['pending_purchases'] = ContinuityPurchase::where('partner_id', $partner->id)
            ->where('is_deleted', 0)->where('status', ContinuityPurchase::STATUS_PENDING)->count();

        return response()->json(['success' => true, 'data' => $data], 200);
    }

    public function update(Request $request, $id)
    {
        try {
            $partner = Partner::where('id', $id)->where('is_deleted', 0)->first();
            if (!$partner) {
                return response()->json(['success' => false, 'message' => 'Not found'], 404);
            }

            $this->normalize($request);
            $validator = $this->validator($request, (int) $partner->id);
            if ($validator->fails()) {
                return response()->json(['errors' => $validator->errors()], 422);
            }

            $oldLogo = $partner->logo;
            $this->fill($partner, $request);
            if ($request->filled('password')) {
                // A password reset ends the partner's current session.
                $partner->password = Hash::make((string) $request->input('password'));
                $partner->remember_token = null;
            }
            if ($request->has('is_active')) {
                $partner->is_active = (int) $request->input('is_active') ? 1 : 0;
                if ($partner->is_active === 0) {
                    $partner->remember_token = null;
                }
            }
            $partner->updated_by = Auth::id();
            $partner->save();

            // A replaced logo is removed from disk once nothing references it.
            app(UploadedFileCleaner::class)->replaced($oldLogo, $partner->logo);

            return response()->json([
                'success' => true,
                'message' => 'Partner updated successfully',
                'data'    => self::presentPartner($partner->fresh()),
                'status'  => 200,
            ], 200);
        } catch (\Throwable $e) {
            Log::error('Partner update failed', ['id' => $id, 'error' => $e->getMessage()]);
            return response()->json(['success' => false, 'message' => 'Something went wrong'], 500);
        }
    }

    /**
     * Soft delete. Refused while the wallet holds money (it is the partner's
     * prepaid balance) or while purchases are waiting for a decision.
     * link_code is released so it can be given to another partner.
     */
    public function destroy($id)
    {
        try {
            return DB::transaction(function () use ($id) {
                $partner = $this->wallet->lockPartner((int) $id);
                if (!$partner) {
                    return response()->json(['success' => false, 'message' => 'Not found'], 404);
                }
                if (!Money::isZero($partner->walletBalance())) {
                    return response()->json([
                        'success' => false,
                        'code'    => 'wallet_not_empty',
                        'message' => 'Partner wallet still holds ' . $partner->walletBalance() . '; deactivate the partner instead.',
                    ], 422);
                }
                $pending = ContinuityPurchase::where('partner_id', $partner->id)
                    ->where('is_deleted', 0)->where('status', ContinuityPurchase::STATUS_PENDING)->count();
                if ($pending > 0) {
                    return response()->json([
                        'success' => false,
                        'code'    => 'pending_purchases',
                        'message' => $pending . ' purchase(s) are still waiting for this partner to decide.',
                    ], 422);
                }

                $partner->is_deleted = 1;
                $partner->is_active = 0;
                $partner->remember_token = null;
                $partner->link_code = null;
                $partner->updated_by = Auth::id();
                $partner->save();

                return response()->json(['success' => true, 'message' => 'Partner deleted successfully', 'status' => 200], 200);
            });
        } catch (\Throwable $e) {
            Log::error('Partner destroy failed', ['id' => $id, 'error' => $e->getMessage()]);
            return response()->json(['success' => false, 'message' => 'Something went wrong'], 500);
        }
    }

    /** PATCH partners/status-update {id, is_active}. Deactivating ends the session. */
    public function statusUpdate(Request $request)
    {
        try {
            $partner = Partner::where('id', $request->input('id'))->where('is_deleted', 0)->first();
            if (!$partner) {
                return response()->json(['message' => 'Data not found', 'status' => 400], 400);
            }
            $isActiveInput = $request->has('is_active') ? $request->input('is_active') : 1;
            $partner->is_active = (int) $isActiveInput ? 1 : 0;
            if ($partner->is_active === 0) {
                $partner->remember_token = null;
            }
            $partner->updated_by = Auth::id();
            $partner->save();

            return response()->json(['message' => 'Status updated successfully', 'status' => 200]);
        } catch (\Throwable $e) {
            Log::error('Partner statusUpdate failed', ['id' => $request->input('id'), 'error' => $e->getMessage()]);
            return response()->json(['message' => 'Something went wrong', 'status' => 500], 500);
        }
    }

    /** POST partners/recharge {partner_id, amount, reference?, remarks?}. */
    public function recharge(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'partner_id' => 'required|integer',
            'amount'     => ['required', function ($attribute, $value, $fail) {
                if (!Money::isValidAmount($value)) {
                    $fail('Amount must be a positive number with at most 2 decimals (max 99999999.99).');
                }
            }],
            'reference'  => 'nullable|string|max:100',
            'remarks'    => 'nullable|string|max:500',
        ], [
            'partner_id.required' => 'Partner is required',
            'amount.required'     => 'Amount is required',
        ]);
        if ($validator->fails()) {
            return response()->json(['errors' => $validator->errors()], 422);
        }

        try {
            $txn = $this->wallet->recharge(
                (int) $request->input('partner_id'),
                Money::of(Money::raw($request->input('amount'))),
                $request->input('reference') ?: null,
                $request->input('remarks') ?: null,
                (int) Auth::id()
            );

            return response()->json([
                'success' => true,
                'message' => 'Wallet recharged successfully',
                'data'    => [
                    'transaction_id' => (int) $txn->id,
                    'amount'         => Money::of($txn->amount),
                    'wallet_balance' => Money::of($txn->balance_after),
                ],
            ], 200);
        } catch (PartnerWalletException $e) {
            return response()->json($e->body(), $e->httpStatus);
        } catch (\Throwable $e) {
            Log::error('Partner recharge failed', ['partner_id' => $request->input('partner_id'), 'error' => $e->getMessage()]);
            return response()->json(['success' => false, 'message' => 'Something went wrong'], 500);
        }
    }

    /**
     * Admin wallet correction or withdrawal.
     * Body: partner_id, kind (adjustment_credit | adjustment_debit | withdrawal),
     * amount (> 0, ≤ 2 decimals), reference (required for withdrawal: payment UTR/cheque),
     * remarks (reason, required).
     */
    public function adjustWallet(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'partner_id' => 'required|integer',
            'kind'       => 'required|in:adjustment_credit,adjustment_debit,withdrawal',
            'amount'     => ['required', function ($attribute, $value, $fail) {
                if (!Money::isValidAmount($value)) {
                    $fail('Amount must be a positive number with at most 2 decimals (max 99999999.99).');
                }
            }],
            'reference'  => 'required_if:kind,withdrawal|nullable|string|max:100',
            'remarks'    => 'required|string|min:3|max:500',
        ], [
            'partner_id.required'   => 'Partner is required',
            'kind.in'               => 'Choose add (correction), deduct (correction) or withdrawal',
            'amount.required'       => 'Amount is required',
            'reference.required_if' => 'Enter the payment reference (UTR / cheque no.) for a withdrawal',
            'remarks.required'      => 'Enter the reason',
        ]);
        if ($validator->fails()) {
            return response()->json(['errors' => $validator->errors()], 422);
        }

        try {
            $txn = $this->wallet->adjust(
                (int) $request->input('partner_id'),
                (string) $request->input('kind'),
                Money::of(Money::raw($request->input('amount'))),
                $request->input('reference') ?: null,
                trim((string) $request->input('remarks')),
                (int) Auth::id()
            );

            return response()->json([
                'success' => true,
                'message' => $txn->type === PartnerWalletTransaction::TYPE_WITHDRAWAL ? 'Withdrawal recorded' : 'Wallet adjusted',
                'data'    => [
                    'transaction_id' => (int) $txn->id,
                    'type'           => $txn->type,
                    'direction'      => $txn->direction,
                    'amount'         => Money::of($txn->amount),
                    'wallet_balance' => Money::of($txn->balance_after),
                ],
            ], 200);
        } catch (PartnerWalletException $e) {
            return response()->json($e->body(), $e->httpStatus);
        } catch (\Throwable $e) {
            Log::error('Partner wallet adjustment failed', ['partner_id' => $request->input('partner_id'), 'error' => $e->getMessage()]);
            return response()->json(['success' => false, 'message' => 'Something went wrong'], 500);
        }
    }

    // ---------------------------------------------------------------------

    private function normalize(Request $request): void
    {
        $merge = [];
        if ($request->has('mobile')) {
            $merge['mobile'] = MobileNumber::normalize($request->input('mobile'));
        }
        if ($request->filled('gstin')) {
            $merge['gstin'] = strtoupper(trim((string) $request->input('gstin')));
        }
        if ($request->filled('link_code')) {
            $merge['link_code'] = strtolower(trim((string) $request->input('link_code')));
        }
        if ($merge) {
            $request->merge($merge);
        }
    }

    private function validator(Request $request, ?int $id)
    {
        $validator = Validator::make($request->all(), [
            'company_name'   => 'required|string|max:190',
            'contact_person' => 'nullable|string|max:150',
            'mobile'         => ['required', new MobileNumber()],
            'email'          => 'nullable|email|max:190',
            'address_line1'  => 'required|string|max:255',
            'address_line2'  => 'nullable|string|max:255',
            'city'           => 'required|string|max:100',
            'state'          => 'required|string|max:100',
            'pincode'        => ['required', 'regex:/^\d{6}$/'],
            'gstin'          => ['nullable', 'regex:/^\d{2}[A-Z]{5}\d{4}[A-Z][1-9A-Z]Z[0-9A-Z]$/'],
            'logo'           => 'nullable|string|max:255',
            'commission_pct' => ['required', function ($attribute, $value, $fail) {
                if (!Money::isValidPct($value)) {
                    $fail('Commission % must be between 0 and 100 with at most 2 decimals.');
                }
            }],
            'mode'           => 'required|in:' . implode(',', Partner::MODES),
            'link_code'      => ['nullable', 'regex:/^[a-z0-9_-]{2,50}$/', new UniqueActive('partners', 'link_code', $id)],
            'username'       => ['required', 'regex:/^[A-Za-z0-9._-]{4,100}$/', new UniqueActive('partners', 'username', $id)],
            'password'       => $id === null ? 'required|string|min:8|max:100' : 'nullable|string|min:8|max:100',
            'is_active'      => 'nullable|in:0,1,true,false',
        ], [
            'company_name.required'  => 'Company / store name is required',
            'mobile.required'        => 'Mobile is required',
            'address_line1.required' => 'Address is required',
            'city.required'          => 'City is required',
            'state.required'         => 'State is required',
            'pincode.required'       => 'Pincode is required',
            'pincode.regex'          => 'Pincode must be 6 digits',
            'gstin.regex'            => 'GSTIN is not valid',
            'commission_pct.required' => 'Commission % is required',
            'mode.in'                => 'Mode must be manual or auto',
            'link_code.regex'        => 'Link code may only contain lowercase letters, digits, - and _',
            'username.regex'         => 'Username must be 4-100 letters, digits, dot, dash or underscore',
            'password.required'      => 'Password is required',
            'password.min'           => 'Password must be at least 8 characters',
        ]);

        $validator->after(function ($v) use ($request) {
            if ($request->filled('link_code') && $request->input('mode') !== Partner::MODE_AUTO) {
                $v->errors()->add('mode', 'A partner with a link code must be in auto mode.');
            }
            $logo = $request->input('logo');
            if (is_string($logo) && $logo !== '') {
                $name = basename(str_replace('\\', '/', $logo));
                $ext = strtolower(pathinfo($name, PATHINFO_EXTENSION));
                if ($name !== $logo || !in_array($ext, ['jpg', 'jpeg', 'png', 'webp', 'gif', 'svg'], true)) {
                    $v->errors()->add('logo', 'Logo must be an uploaded image (jpg, png, webp, gif or svg).');
                } elseif (!is_file(storage_path('app/public/uploads/final/' . $name))) {
                    $v->errors()->add('logo', 'Uploaded logo file was not found; upload it again.');
                }
            }
        });

        return $validator;
    }

    private function fill(Partner $partner, Request $request): void
    {
        foreach (['company_name', 'contact_person', 'mobile', 'email', 'address_line1', 'address_line2',
                  'city', 'state', 'pincode', 'gstin', 'logo', 'mode', 'username'] as $field) {
            $value = $request->input($field);
            $partner->{$field} = is_string($value) ? (trim($value) === '' ? null : trim($value)) : $value;
        }
        $partner->link_code = $request->filled('link_code') ? (string) $request->input('link_code') : null;
        $partner->commission_pct = Money::of(Money::raw($request->input('commission_pct')));
    }
}
