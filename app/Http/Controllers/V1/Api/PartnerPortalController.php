<?php

namespace App\Http\Controllers\V1\Api;

use App\Http\Controllers\Controller;
use App\Models\ContinuityPurchase;
use App\Models\Partner;
use App\Models\PartnerProduct;
use App\Models\PartnerWalletTransaction;
use App\Services\Money;
use App\Services\PartnerWallet;
use App\Services\PartnerWalletException;
use App\Traits\PartnerListing;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;

/**
 * Everything a signed-in partner can do (guard `partnerjwt`):
 *   - CRUD its own products;
 *   - read its own wallet ledger and its own continuity purchases;
 *   - approve / reject its own pending manual purchases.
 *
 * Every query is scoped to the partner from the token — a partner can never
 * see or touch another partner's rows (an id that is not theirs is a 404).
 */
class PartnerPortalController extends Controller
{
    use PartnerListing;

    public function __construct(private PartnerWallet $wallet)
    {
    }

    private function partner(Request $request): Partner
    {
        return $request->attributes->get('partner');
    }

    // ----- products --------------------------------------------------------

    public function productIndex(Request $request)
    {
        try {
            $params = $this->searchParams($request);
            $query = PartnerProduct::where('partner_id', $this->partner($request)->id)->where('is_deleted', 0);
            if (isset($params['is_active']) && $params['is_active'] !== '') {
                $query->where('is_active', (int) $params['is_active']);
            }
            $search = trim((string) $request->query('search', ''));
            if ($search !== '') {
                $query->where('name', 'like', '%' . $search . '%');
            }
            [$column, $direction] = $this->sorting($request, ['id', 'name', 'mrp', 'sale_price', 'created_at']);

            return $this->listResponse($query, $request, $column, $direction, fn (PartnerProduct $p) => self::presentProduct($p));
        } catch (\Throwable $e) {
            Log::error('Partner product index failed', ['error' => $e->getMessage()]);
            return response()->json(['success' => false, 'message' => 'Something went wrong'], 500);
        }
    }

    public function productShow(Request $request, $id)
    {
        $product = $this->ownProduct($request, $id);
        if (!$product) {
            return response()->json(['success' => false, 'message' => 'Not found'], 404);
        }

        return response()->json(['success' => true, 'data' => self::presentProduct($product)], 200);
    }

    /** POST partner/products (multipart: images[] files). */
    public function productStore(Request $request)
    {
        $validator = $this->productValidator($request, null);
        if ($validator->fails()) {
            return response()->json(['errors' => $validator->errors()], 422);
        }

        $stored = [];
        try {
            $stored = $this->storeImages($request);
            $product = new PartnerProduct();
            $product->partner_id = $this->partner($request)->id;
            $this->fillProduct($product, $request);
            $product->images = $stored;
            $product->is_active = $request->has('is_active') ? ((int) $request->input('is_active') ? 1 : 0) : 1;
            $product->is_deleted = 0;
            $product->save();

            return response()->json([
                'success' => true,
                'message' => 'Product created successfully',
                'data'    => self::presentProduct($product->fresh()),
                'status'  => 200,
            ], 200);
        } catch (\Throwable $e) {
            Storage::disk('public')->delete($stored);
            Log::error('Partner product store failed', ['error' => $e->getMessage()]);
            return response()->json(['success' => false, 'message' => 'Something went wrong'], 500);
        }
    }

    /**
     * POST partner/products/{id} (multipart — PHP does not parse multipart
     * bodies on PUT). keep_images[] = the existing paths to keep, images[] =
     * new files; the result must hold 1..8 images.
     */
    public function productUpdate(Request $request, $id)
    {
        $product = $this->ownProduct($request, $id);
        if (!$product) {
            return response()->json(['success' => false, 'message' => 'Not found'], 404);
        }

        $validator = $this->productValidator($request, $product);
        if ($validator->fails()) {
            return response()->json(['errors' => $validator->errors()], 422);
        }

        $stored = [];
        try {
            $current = is_array($product->images) ? $product->images : [];
            $keep = array_values(array_intersect($current, (array) $request->input('keep_images', [])));
            $stored = $this->storeImages($request);

            $this->fillProduct($product, $request);
            $product->images = array_values(array_merge($keep, $stored));
            if ($request->has('is_active')) {
                $product->is_active = (int) $request->input('is_active') ? 1 : 0;
            }
            $product->save();

            // Photos dropped from the product are unique to it; remove them.
            Storage::disk('public')->delete(array_values(array_diff($current, $keep)));

            return response()->json([
                'success' => true,
                'message' => 'Product updated successfully',
                'data'    => self::presentProduct($product->fresh()),
                'status'  => 200,
            ], 200);
        } catch (\Throwable $e) {
            Storage::disk('public')->delete($stored);
            Log::error('Partner product update failed', ['id' => $id, 'error' => $e->getMessage()]);
            return response()->json(['success' => false, 'message' => 'Something went wrong'], 500);
        }
    }

    public function productDestroy(Request $request, $id)
    {
        $product = $this->ownProduct($request, $id);
        if (!$product) {
            return response()->json(['success' => false, 'message' => 'Not found'], 404);
        }
        $product->is_deleted = 1;
        $product->save();

        return response()->json(['success' => true, 'message' => 'Product deleted successfully', 'status' => 200], 200);
    }

    /** PATCH partner/products/status-update {id, is_active} */
    public function productStatusUpdate(Request $request)
    {
        $product = $this->ownProduct($request, $request->input('id'));
        if (!$product) {
            return response()->json(['message' => 'Data not found', 'status' => 400], 400);
        }
        $isActiveInput = $request->has('is_active') ? $request->input('is_active') : 1;
        $product->is_active = (int) $isActiveInput ? 1 : 0;
        $product->save();

        return response()->json(['message' => 'Status updated successfully', 'status' => 200]);
    }

    // ----- ledger and purchases ---------------------------------------------

    /** GET partner/wallet-transactions — search_param: type, status, fromdate, todate. */
    public function transactions(Request $request)
    {
        try {
            $params = $this->searchParams($request);
            unset($params['partner_id']);
            $query = PartnerWalletTransaction::with(['purchase', 'user:id,first_name,last_name,customer_id,mobile', 'partner'])
                ->where('partner_id', $this->partner($request)->id);
            $this->applyTransactionFilters($query, $params);
            [$column, $direction] = $this->sorting($request, ['id', 'created_at', 'amount', 'type']);

            return $this->listResponse($query, $request, $column, $direction,
                fn (PartnerWalletTransaction $t) => self::presentTransaction($t, 'partner'),
                ['wallet_balance' => Partner::find($this->partner($request)->id)->walletBalance()]);
        } catch (\Throwable $e) {
            Log::error('Partner transactions failed', ['error' => $e->getMessage()]);
            return response()->json(['success' => false, 'message' => 'Something went wrong'], 500);
        }
    }

    /** GET partner/continuity-purchases — search_param: status, source, fromdate, todate (purchase_date). */
    public function purchases(Request $request)
    {
        try {
            $params = $this->searchParams($request);
            unset($params['partner_id']);
            $query = ContinuityPurchase::with(['partner', 'user:id,first_name,last_name,customer_id,mobile'])
                ->where('partner_id', $this->partner($request)->id)
                ->where('is_deleted', 0);
            $this->applyPurchaseFilters($query, $params);
            $this->searchPurchaseUsers($query, trim((string) $request->query('search', '')));
            [$column, $direction] = $this->sorting($request, ['id', 'purchase_date', 'amount', 'status', 'created_at']);

            return $this->listResponse($query, $request, $column, $direction,
                fn (ContinuityPurchase $c) => self::presentPurchase($c, 'partner'));
        } catch (\Throwable $e) {
            Log::error('Partner purchases failed', ['error' => $e->getMessage()]);
            return response()->json(['success' => false, 'message' => 'Something went wrong'], 500);
        }
    }

    public function purchaseShow(Request $request, $id)
    {
        $purchase = $this->ownPurchase($request, $id);
        if (!$purchase) {
            return response()->json(['success' => false, 'message' => 'Not found'], 404);
        }

        return response()->json(['success' => true, 'data' => self::presentPurchase($purchase, 'partner')], 200);
    }

    public function purchaseBill(Request $request, $id, $index)
    {
        $purchase = $this->ownPurchase($request, $id);
        if (!$purchase) {
            return response()->json(['success' => false, 'message' => 'Not found'], 404);
        }

        return $this->streamBill($purchase, $index);
    }

    /** PATCH partner/continuity-purchases/approve {id} */
    public function approve(Request $request)
    {
        $validator = Validator::make($request->all(), ['id' => 'required|integer']);
        if ($validator->fails()) {
            return response()->json(['errors' => $validator->errors()], 422);
        }

        try {
            $result = $this->wallet->approve((int) $request->input('id'), (int) $this->partner($request)->id);
            $purchase = $result['purchase']->load(['partner', 'user']);

            return response()->json([
                'success' => true,
                'message' => 'Purchase approved; commission ' . Money::of($purchase->commission_amount) . ' debited',
                'data'    => self::presentPurchase($purchase, 'partner') + ['wallet_balance_after' => $result['wallet_balance_after']],
            ], 200);
        } catch (PartnerWalletException $e) {
            return response()->json($e->body(), $e->httpStatus);
        } catch (\Throwable $e) {
            Log::error('Partner approve failed', ['id' => $request->input('id'), 'error' => $e->getMessage()]);
            return response()->json(['success' => false, 'message' => 'Something went wrong'], 500);
        }
    }

    /** PATCH partner/continuity-purchases/reject {id, reason} */
    public function reject(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'id'     => 'required|integer',
            'reason' => 'required|string|min:3|max:500',
        ], ['reason.required' => 'A reason is required to reject a purchase']);
        if ($validator->fails()) {
            return response()->json(['errors' => $validator->errors()], 422);
        }

        try {
            $purchase = $this->wallet->reject((int) $request->input('id'), (int) $this->partner($request)->id, trim((string) $request->input('reason')))
                ->load(['partner', 'user']);

            return response()->json([
                'success' => true,
                'message' => 'Purchase rejected',
                'data'    => self::presentPurchase($purchase, 'partner'),
            ], 200);
        } catch (PartnerWalletException $e) {
            return response()->json($e->body(), $e->httpStatus);
        } catch (\Throwable $e) {
            Log::error('Partner reject failed', ['id' => $request->input('id'), 'error' => $e->getMessage()]);
            return response()->json(['success' => false, 'message' => 'Something went wrong'], 500);
        }
    }

    // ---------------------------------------------------------------------

    private function ownProduct(Request $request, $id): ?PartnerProduct
    {
        if (!is_numeric($id)) {
            return null;
        }

        return PartnerProduct::where('id', (int) $id)
            ->where('partner_id', $this->partner($request)->id)
            ->where('is_deleted', 0)
            ->first();
    }

    private function ownPurchase(Request $request, $id): ?ContinuityPurchase
    {
        return ContinuityPurchase::with(['partner', 'user:id,first_name,last_name,customer_id,mobile'])
            ->where('id', (int) $id)
            ->where('partner_id', $this->partner($request)->id)
            ->where('is_deleted', 0)
            ->first();
    }

    private function productValidator(Request $request, ?PartnerProduct $product)
    {
        $money = function ($attribute, $value, $fail) {
            if (!Money::isValidAmount($value)) {
                $fail('The ' . str_replace('_', ' ', $attribute) . ' must be a positive amount with at most 2 decimals.');
            }
        };

        $validator = Validator::make($request->all(), [
            'name'          => 'required|string|max:190',
            'description'   => 'nullable|string|max:5000',
            'mrp'           => ['required', $money],
            'sale_price'    => ['required', $money],
            'uom'           => 'required|in:' . implode(',', PartnerProduct::UOMS),
            'quantity'      => ['required', 'regex:/^\d{1,7}(\.\d{1,3})?$/', 'not_regex:/^0+(\.0+)?$/'],
            'images'        => ($product ? 'nullable' : 'required') . '|array|max:' . PartnerProduct::MAX_IMAGES,
            'images.*'      => 'file|mimes:jpg,jpeg,png,webp|max:5120',
            'keep_images'   => 'nullable|array',
            'keep_images.*' => 'string',
            'is_active'     => 'nullable|in:0,1,true,false',
        ], [
            'images.required' => 'Please upload at least one product image',
            'images.max'      => 'At most ' . PartnerProduct::MAX_IMAGES . ' images per product',
            'images.*.mimes'  => 'Images must be jpg, png or webp',
            'images.*.max'    => 'Each image must be 5 MB or smaller',
            'quantity.regex'  => 'Quantity must be a number with at most 3 decimals',
            'quantity.not_regex' => 'Quantity must be more than zero',
            'uom.in'          => 'Unit must be one of: ' . implode(', ', PartnerProduct::UOMS),
        ]);

        $validator->after(function ($v) use ($request, $product) {
            $mrp = $request->input('mrp');
            $sale = $request->input('sale_price');
            if (Money::isValidAmount($mrp) && Money::isValidAmount($sale)
                && Money::cmp(Money::of(Money::raw($sale)), Money::of(Money::raw($mrp))) > 0) {
                $v->errors()->add('sale_price', 'Sale price cannot be more than the MRP.');
            }
            if ($product) {
                $current = is_array($product->images) ? $product->images : [];
                $keep = array_intersect($current, (array) $request->input('keep_images', []));
                $total = count($keep) + count((array) $request->file('images', []));
                if ($total < 1) {
                    $v->errors()->add('images', 'A product needs at least one image.');
                } elseif ($total > PartnerProduct::MAX_IMAGES) {
                    $v->errors()->add('images', 'At most ' . PartnerProduct::MAX_IMAGES . ' images per product.');
                }
            }
        });

        return $validator;
    }

    private function fillProduct(PartnerProduct $product, Request $request): void
    {
        $product->name = trim((string) $request->input('name'));
        $product->description = $request->filled('description') ? trim((string) $request->input('description')) : null;
        $product->mrp = Money::of(Money::raw($request->input('mrp')));
        $product->sale_price = Money::of(Money::raw($request->input('sale_price')));
        $product->uom = (string) $request->input('uom');
        $product->quantity = (string) $request->input('quantity');
    }

    /** @return list<string> public-disk paths of the newly stored images */
    private function storeImages(Request $request): array
    {
        $paths = [];
        foreach ((array) $request->file('images', []) as $file) {
            $name = Str::uuid() . '.' . strtolower($file->extension() ?: 'jpg');
            $paths[] = $file->storeAs(PartnerProduct::IMAGE_DIR, $name, 'public');
        }

        return $paths;
    }
}
