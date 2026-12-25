<?php

namespace App\Http\Controllers\V1\Api;

use App\Http\Controllers\Controller;
use App\Models\ContinuityPurchase;
use App\Models\Partner;
use App\Models\PartnerProduct;
use App\Services\Money;
use App\Traits\PartnerListing;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;

/**
 * SUW member app (guard `userjwt`):
 *   - partner products, view only (no buying in SUW), searchable by product
 *     or partner name, active partners only;
 *   - continuity purchases: raise one with bill photos, list and view own.
 *
 * A member can raise a purchase only for a MANUAL partner. Auto partners —
 * Starpoint, the link partner — receive purchases only through the signed
 * link (/api/v1/link/*), never from the app.
 */
class PartnerCatalogController extends Controller
{
    use PartnerListing;

    /** Products of live, active partners only. */
    private function visibleProducts()
    {
        return PartnerProduct::with('partner')
            ->where('partner_products.is_deleted', 0)
            ->where('partner_products.is_active', 1)
            ->whereHas('partner', fn ($q) => $q->where('is_deleted', 0)->where('is_active', 1));
    }

    /** GET partner-products — search (product or partner name), search_param.partner_id. */
    public function products(Request $request)
    {
        try {
            $params = $this->searchParams($request);
            $query = $this->visibleProducts();
            if (!empty($params['partner_id'])) {
                $query->where('partner_id', (int) $params['partner_id']);
            }
            $search = trim((string) $request->query('search', ''));
            if ($search !== '') {
                $like = '%' . $search . '%';
                $query->where(function ($q) use ($like) {
                    $q->where('name', 'like', $like)
                        ->orWhereHas('partner', fn ($p) => $p->where('company_name', 'like', $like));
                });
            }
            [$column, $direction] = $this->sorting($request, ['id', 'name', 'sale_price', 'mrp', 'created_at']);

            return $this->listResponse($query, $request, $column, $direction, fn (PartnerProduct $p) => self::presentProduct($p, true));
        } catch (\Throwable $e) {
            Log::error('Partner catalog products failed', ['error' => $e->getMessage()]);
            return response()->json(['success' => false, 'message' => 'Something went wrong'], 500);
        }
    }

    public function productShow($id)
    {
        $product = $this->visibleProducts()->where('id', (int) $id)->first();
        if (!$product) {
            return response()->json(['success' => false, 'message' => 'Not found'], 404);
        }

        return response()->json(['success' => true, 'data' => self::presentProduct($product, true)], 200);
    }

    /** GET partners-list — active partners, with whether a purchase can be raised. */
    public function partners(Request $request)
    {
        $search = trim((string) $request->query('search', ''));
        $rows = Partner::where('is_deleted', 0)->where('is_active', 1)
            ->when($search !== '', fn ($q) => $q->where('company_name', 'like', '%' . $search . '%'))
            ->orderBy('company_name')
            ->get();

        return response()->json([
            'success' => true,
            'message' => 'Success',
            'data'    => $rows->map(fn (Partner $p) => self::partnerBrief($p) + [
                'address' => trim(implode(', ', array_filter([$p->address_line1, $p->address_line2, $p->city, $p->state, $p->pincode]))),
                'can_raise_purchase' => self::acceptsAppPurchases($p),
            ])->values(),
        ], 200);
    }

    private static function acceptsAppPurchases(Partner $p): bool
    {
        return $p->mode === Partner::MODE_MANUAL && $p->link_code === null;
    }

    // ----- continuity purchases ---------------------------------------------

    /** POST continuity-purchases (multipart: bill_images[] files). */
    public function store(Request $request)
    {
        $today = now()->toDateString();
        $validator = Validator::make($request->all(), [
            'partner_id'    => 'required|integer',
            'amount'        => ['required', function ($attribute, $value, $fail) {
                if (!Money::isValidAmount($value)) {
                    $fail('Amount must be a positive number with at most 2 decimals.');
                }
            }],
            'purchase_date' => 'required|date_format:Y-m-d|before_or_equal:' . $today,
            'bill_images'   => 'required|array|min:1|max:' . ContinuityPurchase::MAX_BILL_IMAGES,
            'bill_images.*' => 'file|mimes:jpg,jpeg,png,webp|max:5120',
            'remarks'       => 'nullable|string|max:500',
        ], [
            'partner_id.required'          => 'Please choose the store',
            'amount.required'              => 'Bill amount is required',
            'purchase_date.required'       => 'Purchase date is required',
            'purchase_date.before_or_equal' => 'Purchase date cannot be in the future',
            'bill_images.required'         => 'Please upload the bill photo(s)',
            'bill_images.min'              => 'Please upload the bill photo(s)',
            'bill_images.max'              => 'At most ' . ContinuityPurchase::MAX_BILL_IMAGES . ' bill photos',
            'bill_images.*.mimes'          => 'Bill photos must be jpg, png or webp',
            'bill_images.*.max'            => 'Each bill photo must be 5 MB or smaller',
        ]);

        $partner = null;
        $validator->after(function ($v) use ($request, &$partner) {
            if (!$request->filled('partner_id')) {
                return;
            }
            $partner = Partner::where('id', (int) $request->input('partner_id'))
                ->where('is_deleted', 0)->where('is_active', 1)->first();
            if (!$partner) {
                $v->errors()->add('partner_id', 'Store not found');
            } elseif (!self::acceptsAppPurchases($partner)) {
                $v->errors()->add('partner_id', 'Purchases from ' . $partner->company_name . ' are recorded automatically; they cannot be added here.');
            }
        });

        if ($validator->fails()) {
            return response()->json(['errors' => $validator->errors()], 422);
        }

        $userId = (int) Auth::id();
        $amount = Money::of(Money::raw($request->input('amount')));

        // A double-tap guard, not a business rule: the same bill can't be
        // waiting twice. A genuinely separate purchase can be added once the
        // partner has decided the first.
        $duplicate = ContinuityPurchase::where('user_id', $userId)
            ->where('partner_id', $partner->id)
            ->where('amount', $amount)
            ->where('purchase_date', $request->input('purchase_date'))
            ->where('status', ContinuityPurchase::STATUS_PENDING)
            ->where('is_deleted', 0)
            ->exists();
        if ($duplicate) {
            return response()->json([
                'errors' => ['amount' => ['This purchase is already waiting for the store to approve.']],
            ], 422);
        }

        $stored = [];
        try {
            foreach ((array) $request->file('bill_images', []) as $file) {
                $name = Str::uuid() . '.' . strtolower($file->extension() ?: 'jpg');
                $stored[] = $file->storeAs(ContinuityPurchase::BILL_DIR, $name, 'local');
            }

            $purchase = DB::transaction(function () use ($request, $partner, $userId, $amount, $stored) {
                $purchase = new ContinuityPurchase();
                $purchase->partner_id = $partner->id;
                $purchase->user_id = $userId;
                $purchase->amount = $amount;
                $purchase->purchase_date = (string) $request->input('purchase_date');
                $purchase->bill_images = $stored;
                $purchase->remarks = $request->filled('remarks') ? trim((string) $request->input('remarks')) : null;
                $purchase->source = ContinuityPurchase::SOURCE_APP;
                $purchase->status = ContinuityPurchase::STATUS_PENDING;
                $purchase->commission_reversed = '0.00';
                $purchase->is_active = 1;
                $purchase->is_deleted = 0;
                $purchase->created_by = $userId;
                $purchase->updated_by = $userId;
                $purchase->save();
                $purchase->purchase_ref = ContinuityPurchase::refFor($purchase->id);
                $purchase->save();

                return $purchase;
            });

            return response()->json([
                'success' => true,
                'message' => 'Purchase submitted; the store will review it',
                'data'    => self::presentPurchase($purchase->load('partner'), 'user'),
                'status'  => 200,
            ], 200);
        } catch (\Throwable $e) {
            Storage::disk('local')->delete($stored);
            Log::error('Continuity purchase store failed', ['user_id' => $userId, 'error' => $e->getMessage()]);
            return response()->json(['success' => false, 'message' => 'Something went wrong'], 500);
        }
    }

    /** GET continuity-purchases — own; search_param: status, partner_id, fromdate, todate. */
    public function index(Request $request)
    {
        try {
            $params = $this->searchParams($request);
            $query = ContinuityPurchase::with('partner')
                ->where('user_id', (int) Auth::id())
                ->where('is_deleted', 0);
            $this->applyPurchaseFilters($query, $params);
            [$column, $direction] = $this->sorting($request, ['id', 'purchase_date', 'amount', 'status', 'created_at']);

            return $this->listResponse($query, $request, $column, $direction, fn (ContinuityPurchase $c) => self::presentPurchase($c, 'user'));
        } catch (\Throwable $e) {
            Log::error('Continuity purchase index failed', ['error' => $e->getMessage()]);
            return response()->json(['success' => false, 'message' => 'Something went wrong'], 500);
        }
    }

    public function show($id)
    {
        $purchase = $this->ownPurchase($id);
        if (!$purchase) {
            return response()->json(['success' => false, 'message' => 'Not found'], 404);
        }

        return response()->json(['success' => true, 'data' => self::presentPurchase($purchase, 'user')], 200);
    }

    public function bill($id, $index)
    {
        $purchase = $this->ownPurchase($id);
        if (!$purchase) {
            return response()->json(['success' => false, 'message' => 'Not found'], 404);
        }

        return $this->streamBill($purchase, $index);
    }

    private function ownPurchase($id): ?ContinuityPurchase
    {
        return ContinuityPurchase::with('partner')
            ->where('id', (int) $id)
            ->where('user_id', (int) Auth::id())
            ->where('is_deleted', 0)
            ->first();
    }
}
