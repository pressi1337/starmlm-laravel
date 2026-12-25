<?php

namespace App\Http\Controllers\V1\Api;

use App\Exports\ContinuityPurchaseExport;
use App\Exports\PartnerWalletTransactionExport;
use App\Http\Controllers\Controller;
use App\Models\ContinuityPurchase;
use App\Models\PartnerWalletTransaction;
use App\Traits\PartnerListing;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Maatwebsite\Excel\Facades\Excel;

/**
 * Admin views across ALL partners (subadmin.permission:partners):
 *   - partner-wallet-transactions: the ledger; search_param partner_id, type,
 *     status (of the linked purchase), fromdate/todate (created_at);
 *   - admin-continuity-purchases: every purchase; search_param partner_id,
 *     status, source, fromdate/todate (purchase_date).
 * Each list has an Excel export with exactly the same filters.
 */
class PartnerLedgerController extends Controller
{
    use PartnerListing;

    private const TXN_SORTABLE = ['id', 'created_at', 'amount', 'type', 'partner_id'];
    private const PURCHASE_SORTABLE = ['id', 'purchase_date', 'amount', 'status', 'created_at', 'partner_id', 'commission_amount'];

    public function transactions(Request $request)
    {
        try {
            $query = $this->transactionQuery($request);
            $totals = [
                'recharged'  => $this->sumOf($query, PartnerWalletTransaction::TYPE_RECHARGE),
                'commission' => $this->sumOf($query, PartnerWalletTransaction::TYPE_COMMISSION_DEBIT),
                'reversed'   => $this->sumOf($query, PartnerWalletTransaction::TYPE_COMMISSION_REVERSAL),
            ];
            [$column, $direction] = $this->sorting($request, self::TXN_SORTABLE);

            return $this->listResponse($query, $request, $column, $direction,
                fn (PartnerWalletTransaction $t) => self::presentTransaction($t, 'admin'), ['totals' => $totals]);
        } catch (\Throwable $e) {
            Log::error('Admin partner transactions failed', ['error' => $e->getMessage()]);
            return response()->json(['success' => false, 'message' => 'Something went wrong'], 500);
        }
    }

    public function transactionsExport(Request $request)
    {
        try {
            [$column, $direction] = $this->sorting($request, self::TXN_SORTABLE);
            $rows = $this->transactionQuery($request)->orderBy($column, $direction)->orderBy('id', $direction)->get()
                ->map(fn (PartnerWalletTransaction $t) => self::presentTransaction($t, 'admin'));

            return Excel::download(new PartnerWalletTransactionExport($rows), 'partner-transactions.xlsx');
        } catch (\Throwable $e) {
            Log::error('Admin partner transactions export failed', ['error' => $e->getMessage()]);
            return response()->json(['success' => false, 'message' => 'Something went wrong'], 500);
        }
    }

    public function purchases(Request $request)
    {
        try {
            $query = $this->purchaseQuery($request);
            [$column, $direction] = $this->sorting($request, self::PURCHASE_SORTABLE);

            return $this->listResponse($query, $request, $column, $direction,
                fn (ContinuityPurchase $c) => self::presentPurchase($c, 'admin'));
        } catch (\Throwable $e) {
            Log::error('Admin continuity purchases failed', ['error' => $e->getMessage()]);
            return response()->json(['success' => false, 'message' => 'Something went wrong'], 500);
        }
    }

    public function purchasesExport(Request $request)
    {
        try {
            [$column, $direction] = $this->sorting($request, self::PURCHASE_SORTABLE);
            $rows = $this->purchaseQuery($request)->orderBy($column, $direction)->orderBy('id', $direction)->get()
                ->map(fn (ContinuityPurchase $c) => self::presentPurchase($c, 'admin'));

            return Excel::download(new ContinuityPurchaseExport($rows), 'continuity-purchases.xlsx');
        } catch (\Throwable $e) {
            Log::error('Admin continuity purchases export failed', ['error' => $e->getMessage()]);
            return response()->json(['success' => false, 'message' => 'Something went wrong'], 500);
        }
    }

    public function purchaseShow($id)
    {
        $purchase = $this->findPurchase($id);
        if (!$purchase) {
            return response()->json(['success' => false, 'message' => 'Not found'], 404);
        }
        $data = self::presentPurchase($purchase, 'admin');
        $data['meta'] = $purchase->meta;
        $data['transactions'] = PartnerWalletTransaction::with(['partner', 'purchase', 'user', 'creator'])
            ->where('continuity_purchase_id', $purchase->id)->orderBy('id')->get()
            ->map(fn (PartnerWalletTransaction $t) => self::presentTransaction($t, 'admin'))->values();

        return response()->json(['success' => true, 'data' => $data], 200);
    }

    public function purchaseBill($id, $index)
    {
        $purchase = $this->findPurchase($id);
        if (!$purchase) {
            return response()->json(['success' => false, 'message' => 'Not found'], 404);
        }

        return $this->streamBill($purchase, $index);
    }

    // ---------------------------------------------------------------------

    private function findPurchase($id): ?ContinuityPurchase
    {
        return ContinuityPurchase::with(['partner', 'user'])->where('id', (int) $id)->where('is_deleted', 0)->first();
    }

    private function transactionQuery(Request $request): Builder
    {
        $query = PartnerWalletTransaction::with(['partner', 'purchase', 'user', 'creator']);
        $this->applyTransactionFilters($query, $this->searchParams($request));

        $search = trim((string) $request->query('search', ''));
        if ($search !== '') {
            $like = '%' . $search . '%';
            $query->where(function ($q) use ($like) {
                $q->where('reference', 'like', $like)
                    ->orWhere('external_ref', 'like', $like)
                    ->orWhere('remarks', 'like', $like)
                    ->orWhereHas('partner', fn ($p) => $p->where('company_name', 'like', $like)->orWhere('partner_code', 'like', $like));
            });
        }

        return $query;
    }

    private function purchaseQuery(Request $request): Builder
    {
        $query = ContinuityPurchase::with(['partner', 'user'])->where('is_deleted', 0);
        $this->applyPurchaseFilters($query, $this->searchParams($request));
        $this->searchPurchaseUsers($query, trim((string) $request->query('search', '')));

        return $query;
    }

    /** Exact sum of one type over the filtered set, as a 2-decimal string. */
    private function sumOf(Builder $query, string $type): string
    {
        $sum = (clone $query)->where('type', $type)->sum('amount');

        return \App\Services\Money::of(is_string($sum) ? $sum : (string) $sum);
    }
}
