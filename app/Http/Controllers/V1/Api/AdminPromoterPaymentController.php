<?php

namespace App\Http\Controllers\V1\Api;

use App\Exports\PromoterPaymentExport;
use App\Http\Controllers\Controller;
use App\Models\ProductPrice;
use App\Models\PromoterPayment;
use App\Services\PaymentSettlement;
use App\Traits\HandlesJson;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Maatwebsite\Excel\Facades\Excel;

/**
 * Admin "Payments" — every product pack payment across all promoters:
 * online attempts (including failed and abandoned ones), online part
 * payments, cash/offline collections, and refunds.
 *
 * Follows the standard list contract (sort_column, sort_direction, page_size,
 * page_number, search, search_param with fromdate/todate).
 */
class AdminPromoterPaymentController extends Controller
{
    use HandlesJson;

    protected array $sortable = ['id', 'created_at', 'paid_at', 'amount', 'status', 'level'];

    /**
     * search_param keys:
     *   status  0..4 (PromoterPayment::STATUS_*)
     *   method  online | offline
     *   level   0..4
     *   user_promoter_id  one pack request (the Pin Requests eye popup)
     *   fromdate / todate  (created_at)
     */
    protected array $filterable = ['status', 'method', 'level', 'user_promoter_id'];

    public function __construct(private PaymentSettlement $settlement)
    {
    }

    /** GET promoter-payments */
    public function index(Request $request)
    {
        $search = trim((string) $request->query('search', ''));
        $params = $this->safeJsonDecode($request->query('search_param', '{}'));
        [$sortColumn, $sortDirection] = $this->sorting($request);

        $pageSize = (int) $request->query('page_size', 10);
        $pageNumber = max(1, (int) $request->query('page_number', 1));

        $query = $this->buildQuery($params, $search);
        $total = (clone $query)->count();

        // Totals over the filtered set (not just this page). The cards follow
        // every filter except Status — they are a per-status breakdown, so
        // picking "Failed" must not turn Collected into 0.
        $statsParams = is_array($params) ? $params : [];
        unset($statsParams['status']);
        $statsBase = fn () => $this->buildQuery($statsParams, $search);
        $stats = [
            'collected'   => (float) $statsBase()->where('status', PromoterPayment::STATUS_SUCCESS)->sum('amount'),
            'refunded'    => (float) $statsBase()->where('status', PromoterPayment::STATUS_REFUNDED)->sum('amount'),
            'success'     => $statsBase()->where('status', PromoterPayment::STATUS_SUCCESS)->count(),
            'failed'      => $statsBase()->whereIn('status', [PromoterPayment::STATUS_FAILED, PromoterPayment::STATUS_CANCELLED])->count(),
            'pending'     => $statsBase()->where('status', PromoterPayment::STATUS_INITIATED)->count(),
            'refund_count'=> $statsBase()->where('status', PromoterPayment::STATUS_REFUNDED)->count(),
        ];

        $rows = $query->with('user:id,username,first_name,last_name,mobile,customer_id')
            ->orderBy($sortColumn, $sortDirection)
            ->orderBy('id', $sortDirection)
            ->when($pageSize > 0, fn ($q) => $q->skip(($pageNumber - 1) * $pageSize)->take($pageSize))
            ->get();

        $products = ProductPrice::whereIn('level', $rows->pluck('level')->unique()->all())
            ->where('is_deleted', 0)->get()->keyBy('level');

        $data = $rows->map(function (PromoterPayment $p) use ($products) {
            $row = $this->settlement->present($p);
            $row['id'] = (int) $p->id;
            $row['user_promoter_id'] = (int) $p->user_promoter_id;
            $row['product_name'] = $products[$p->level]->product_name ?? null;
            $row['display_status'] = $this->displayStatus($p);
            $row['user'] = $p->user ? [
                'id'          => (int) $p->user->id,
                'username'    => $p->user->username,
                'name'        => trim(($p->user->first_name ?? '') . ' ' . ($p->user->last_name ?? '')),
                'mobile'      => $p->user->mobile,
                'customer_id' => $p->user->customer_id,
            ] : null;
            $row['created_at_formatted'] = $p->created_at ? $p->created_at->format('d-m-Y h:i A') : '-';
            return $row;
        })->values();

        return response()->json([
            'success'  => true,
            'message'  => 'Success',
            'data'     => $data,
            'stats'    => $stats,
            'pageInfo' => [
                'page_size'     => $pageSize,
                'page_number'   => $pageNumber,
                'total_pages'   => $pageSize > 0 ? (int) ceil($total / $pageSize) : 1,
                'total_records' => $total,
            ],
        ], 200);
    }

    /** GET promoter-payments/export/excel — same filters, unpaginated. */
    public function export(Request $request)
    {
        try {
            $search = trim((string) $request->query('search', ''));
            $params = $this->safeJsonDecode($request->query('search_param', '{}'));
            [$sortColumn, $sortDirection] = $this->sorting($request);

            $rows = $this->buildQuery($params, $search)
                ->with('user:id,username,first_name,last_name,mobile,customer_id')
                ->orderBy($sortColumn, $sortDirection)
                ->orderBy('id', $sortDirection)
                ->get();

            $rows->each(fn (PromoterPayment $p) => $p->setAttribute('display_status', $this->displayStatus($p)));

            return Excel::download(new PromoterPaymentExport($rows), 'payments.xlsx');
        } catch (\Throwable $e) {
            Log::error('Promoter payment export failed', ['error' => $e->getMessage()]);
            return response()->json(['success' => false, 'message' => 'Something went wrong'], 500);
        }
    }

    // ---------------------------------------------------------------------

    private function sorting(Request $request): array
    {
        // The console sends sortBy/sortDir; the documented names are sort_column/sort_direction.
        $column = $request->query('sort_column', $request->query('sortBy', 'created_at'));
        if (!in_array($column, $this->sortable, true)) {
            $column = 'created_at';
        }
        $direction = strtoupper((string) $request->query('sort_direction', $request->query('sortDir', 'DESC'))) === 'ASC' ? 'ASC' : 'DESC';
        return [$column, $direction];
    }

    private function buildQuery($params, string $search): Builder
    {
        $params = is_array($params) ? $params : [];
        $query = PromoterPayment::query()->where('is_deleted', 0);

        foreach ($this->filterable as $key) {
            $value = $params[$key] ?? null;
            if ($value === null || $value === '') {
                continue;
            }
            if ($key === 'method') {
                $value === 'offline'
                    ? $query->where('settled_via', 'offline')
                    : $query->where(fn ($q) => $q->whereNull('settled_via')->orWhere('settled_via', '!=', 'offline'));
            } else {
                $query->where($key, (int) $value);
            }
        }

        $from = $params['fromdate'] ?? null;
        $to = $params['todate'] ?? null;
        if ($from && $to) {
            $query->whereBetween('created_at', [date('Y-m-d 00:00:00', strtotime($from)), date('Y-m-d 23:59:59', strtotime($to))]);
        } elseif ($from) {
            $query->where('created_at', '>=', date('Y-m-d 00:00:00', strtotime($from)));
        } elseif ($to) {
            $query->where('created_at', '<=', date('Y-m-d 23:59:59', strtotime($to)));
        }

        if ($search !== '') {
            $like = '%' . $search . '%';
            $query->where(function ($q) use ($like) {
                $q->where('order_id', 'like', $like)
                  ->orWhere('transaction_id', 'like', $like)
                  ->orWhere('refund_reference', 'like', $like)
                  ->orWhereHas('user', function ($u) use ($like) {
                      $u->where('username', 'like', $like)
                        ->orWhere('first_name', 'like', $like)
                        ->orWhere('last_name', 'like', $like)
                        ->orWhere('mobile', 'like', $like)
                        ->orWhere('customer_id', 'like', $like);
                  });
            });
        }

        return $query;
    }

    /** status_label, except an online attempt left open 30+ minutes is "not_completed". */
    private function displayStatus(PromoterPayment $p): string
    {
        if ((int) $p->status === PromoterPayment::STATUS_INITIATED
            && $p->created_at && $p->created_at->lt(now()->subMinutes(30))) {
            return 'not_completed';
        }
        return PromoterPayment::STATUS_LABELS[(int) $p->status] ?? 'pending';
    }
}
