<?php

namespace App\Http\Controllers\V1\Api;

use App\Http\Controllers\Controller;
use App\Traits\HandlesJson;
use App\Models\AdditionalScratchReferral;
use App\Models\EarningHistory;
use App\Models\ReferralScratchLevel;
use App\Models\ScratchCard;
use App\Models\User;
use App\Models\UserPromoter;
use App\Models\PromoterBoxRequest;
use App\Models\OfferPoint;
use App\Models\ProductPrice;
use App\Models\PromoterPayment;
use App\Services\PromoterPinService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Validator;
use App\Exports\PinRequestExport;
use Maatwebsite\Excel\Facades\Excel;

class UserPromoterController extends Controller
{
    use HandlesJson;
    /**
     * Display a listing of the resource.
     */
    protected $messages;
    protected array $sortable = ['created_at', 'level', 'status', 'updated_at'];
    protected array $filterable = ['level', 'status', 'user_id', 'fromdate', 'todate'];
    public function __construct()
    {
        $this->messages = [
            "level.required" => "Level Required",
            "level.integer" => "Level must be an integer",
            "level.min" => "Level must be at least 1",
            "level.max" => "Level must be at most 4",
            "pin.required" => "Pin Required",
            "pin.string" => "Pin must be a string",
            "gift_delivery_type.required" => "Gift delivery type Required",
            "gift_delivery_type.integer" => "Gift delivery type must be an integer",
            "gift_delivery_type.in" => "Gift delivery type must be 1 or 2",
            "gift_delivery_address.string" => "Gift delivery address must be a string",
            "gift_delivery_address.max" => "Gift delivery address must be at most 500 characters",
            "wh_number" => "required",
            "wh_number.max" => "WH number must be at most 50 characters",
        ];
    }

    /**
     * Refuse a sub-admin who has not been granted Pin Requests.
     *
     * The user-promoters resource and its export sit in the shared
     * auth:jwt,userjwt route group, which cannot carry the
     * subadmin.permission middleware — so the check has to happen in the
     * controller. The pin ACTIONS (generate/term-raised/rejected) are in the
     * admin group and are gated by that middleware instead.
     *
     * Sub-admins granted the permission now have FULL access: every promoter
     * level, same as a super-admin. There used to be an extra restriction to
     * levels 0 and 1; it is gone deliberately.
     */
    private function denyIfCannotSeePinRequests()
    {
        $actor = Auth::user();
        if ($actor && (int) $actor->role === User::ROLE_SUB_ADMIN
            && !$actor->hasAdminPermission('pin_requests')) {
            return response()->json([
                'success' => false,
                'message' => 'You do not have permission to view pin requests.',
                'code'    => 'forbidden',
            ], 403);
        }

        return null;
    }

    public function dashboard(Request $request)
    {
        try {
            $user = Auth::user();

            // Fetch user financial data
            $userData = $user->only([
                'quiz_total_earning',
                'quiz_total_withdraw',
                'scratch_total_earning',
                'scratch_total_withdraw',
                'saving_total_earning',
                'saving_total_withdraw',
                'current_promoter_level',
                'is_distributor',
                'distributor_activated_at',
                'customer_id',
                'username',
            ]);

            // Wallet mappings
            $wallets = [
                'cash_wallet' => $userData['quiz_total_earning'] - $userData['quiz_total_withdraw'],
                'scratch_wallet' => $userData['scratch_total_earning'] - $userData['scratch_total_withdraw'],
                'grow_wallet' => $userData['saving_total_earning'] - $userData['saving_total_withdraw'],
            ];

             // Additional user data
            $totalReferrals = User::where('referred_by', $user->id)->where('is_deleted', 0)->count();
            $activeReferrals = User::where('referred_by', $user->id)
                ->where('is_deleted', 0)
                ->where('is_active', 1)
                ->count();

            // Daily video status
            $dailyVideoController = new DailyVideoController();
            $dailyVideoResponse = $dailyVideoController->todayVideostatus();
            $dailyVideoData = json_decode($dailyVideoResponse->getContent(), true);
            $dailyVideoWatched = $dailyVideoData['data']['watched'] ?? 0;

            // Training video status
            $trainingController = new UserTrainingController();
            $trainingResponse = $trainingController->getCurrentTrainingVideo();
            $trainingData = json_decode($trainingResponse->getContent(), true);
            $training = $trainingData['data']['training'] ?? null;
            $trainingStatus = $trainingData['data']['training_status'] ?? 0;
            $trainingAvailable = $training ? 1 : 0;
            $finalTrainingStatus = ($trainingStatus == 2) ? 2 : $trainingAvailable;

            $dashboardData = array_merge($userData, $wallets, [
                'daily_video_watched' => $dailyVideoWatched,
                'training_status' => $finalTrainingStatus,
                'total_referrals' => $totalReferrals,
                'active_referrals' => $activeReferrals,
            ]);

            return response()->json([
                'success' => true,
                'message' => 'Dashboard data retrieved successfully',
                'data' => $dashboardData,
            ], 200);
        } catch (\Throwable $e) {
            Log::error('Dashboard API failed', ['error' => $e->getMessage(), 'trace' => $e->getTraceAsString()]);
            return response()->json(['message' => 'Something went wrong', 'status' => 500], 500);
        }
    }
    public function index(Request $request)
    {
        // The user-promoters resource lives in the shared auth:jwt,userjwt
        // group, so we can't gate sub-admin access via route middleware here.
        // Sub-admin without the pin-requests permission gets 403; end users
        // (role=2) still hit this for their own promoter records via other
        // methods on this controller — index is the admin listing.
        if ($error = $this->denyIfCannotSeePinRequests()) {
            return $error;
        }

        // Default sorting
        $sort_column = $request->query('sort_column', 'created_at');
        $sort_direction = $request->query('sort_direction', 'DESC');

        // Pagination parameters
        $page_size = (int) $request->query('page_size', 10); // Default to 10 items per page
        $page_number = (int) $request->query('page_number', 1);
        $search_term = $request->query('search', '');

        // Parse search_param JSON safely
        $search_param = $this->safeJsonDecode($request->query('search_param', '{}'));

        // Start building the query
        $query = UserPromoter::query();

        // Apply default filters
        $query->where('is_deleted', 0);

        // Apply search_param filters
        foreach ($search_param as $key => $value) {
            if ($value === '' || $value === null) {
                continue;
            }
            if (in_array($key, $this->filterable, true)) {
                if (is_array($value)) {
                    if (!empty($value)) {
                        // Use whereIn for array values
                        $query->whereIn($key, $value);
                    }
                } else {
                    if ($key === 'fromdate' || $key === 'todate') {
                        // Handle date range filtering
                        continue; // Skip individual processing, handle together below
                    } else {
                        $query->where($key, $value);
                    }
                }
            }
        }

        // Handle date range filtering separately
        $fromDate = $search_param['fromdate'] ?? null;
        $toDate = $search_param['todate'] ?? null;
        if ($fromDate && $toDate) {
            // Whole days: the To date itself is included (a plain whereBetween
            // stopped at 00:00 of the To date and left that day out).
            $query->whereDate('created_at', '>=', $fromDate)->whereDate('created_at', '<=', $toDate);
        } elseif ($fromDate) {
            $query->whereDate('created_at', '>=', $fromDate);
        } elseif ($toDate) {
            $query->whereDate('created_at', '<=', $toDate);
        }

        // Apply search filter on title and description
        if (!empty($search_term)) {
            $query->where(function ($q) use ($search_term) {
                $q->where('level', 'LIKE', '%' . $search_term . '%')
                ->orWhereHas('user', function($userQuery) use ($search_term) {
                    $userQuery->where('username', 'LIKE', '%' . $search_term . '%')
                             ->orWhere('first_name', 'LIKE', '%' . $search_term . '%')
                             ->orWhere('last_name', 'LIKE', '%' . $search_term . '%')
                             ->orWhere('mobile', 'LIKE', '%' . $search_term . '%');
                });
            });
        }

        // Get total records for pagination
        $total_records = $query->count();

        // Aggregate cards — same scope as the list (date range + search +
        // level filter) but ignore the status dropdown, so each status tile
        // stays meaningful. Built fresh to avoid breaking the builder's
        // where/bindings sync.
        $levelFilter = $search_param['level'] ?? null;
        $statsBase = function () use ($fromDate, $toDate, $search_term, $levelFilter) {
            $q = UserPromoter::query()->where('is_deleted', 0);
            if (is_array($levelFilter)) {
                if (!empty($levelFilter)) {
                    $q->whereIn('level', $levelFilter);
                }
            } elseif ($levelFilter !== null && $levelFilter !== '') {
                $q->where('level', $levelFilter);
            }
            if ($fromDate && $toDate) {
                // Whole days: the To date itself is included (a plain whereBetween
                // stopped at 00:00 of the To date and left that day out).
                $q->whereDate('created_at', '>=', $fromDate)->whereDate('created_at', '<=', $toDate);
            } elseif ($fromDate) {
                $q->whereDate('created_at', '>=', $fromDate);
            } elseif ($toDate) {
                $q->whereDate('created_at', '<=', $toDate);
            }
            if (!empty($search_term)) {
                $q->where(function ($qq) use ($search_term) {
                    $qq->where('level', 'LIKE', '%' . $search_term . '%')
                        ->orWhereHas('user', function ($userQuery) use ($search_term) {
                            $userQuery->where('username', 'LIKE', '%' . $search_term . '%')
                                ->orWhere('first_name', 'LIKE', '%' . $search_term . '%')
                                ->orWhere('last_name', 'LIKE', '%' . $search_term . '%')
                                ->orWhere('mobile', 'LIKE', '%' . $search_term . '%');
                        });
                });
            }
            return $q;
        };

        $stats = [
            'pending_promoters'   => $statsBase()->where('status', UserPromoter::PIN_STATUS_PENDING)->count(),
            'approved_promoters'  => $statsBase()->where('status', UserPromoter::PIN_STATUS_APPROVED)->count(),
            'activated_promoters' => $statsBase()->where('status', UserPromoter::PIN_STATUS_ACTIVATED)->count(),
            'rejected_promoters'  => $statsBase()->where('status', UserPromoter::PIN_STATUS_REJECTED)->count(),
        ];

        // Apply sorting and pagination
        $user_promoters = $query->orderBy($sort_column, $sort_direction)
            ->when($page_size > 0, function ($q) use ($page_size, $page_number) {
                return $q->skip(($page_number - 1) * $page_size)
                    ->take($page_size);
            })
            ->with('user')
            ->get();

        // Plan payment per request, so the console can show Paid/Unpaid and
        // keep Generate Pin closed until the money is in. One query per page.
        $payments = $this->planPaymentsFor($user_promoters->pluck('id')->all());

        $pins = app(PromoterPinService::class);
        $user_promoters = $user_promoters->map(function ($user_promoter) use ($payments, $pins) {
                $user_promoter->created_at_formatted = $user_promoter->created_at
                    ? $user_promoter->created_at->format('d-m-Y h:i A')
                    : '-';
                $user_promoter->updated_at_formatted = $user_promoter->updated_at
                    ? $user_promoter->updated_at->format('d-m-Y h:i A')
                    : '-';

                $price = ProductPrice::forLevel($user_promoter->level);
                $rows = $payments[$user_promoter->id] ?? collect();
                $successes = $rows->where('status', PromoterPayment::STATUS_SUCCESS);
                $refunds = $rows->where('status', PromoterPayment::STATUS_REFUNDED);
                $due = $user_promoter->payable_amount !== null
                    ? (float) $user_promoter->payable_amount
                    : $price?->packPrice();
                $paidAmount = round((float) $successes->sum('amount'), 2);
                $balance = $due === null ? null : max(0.0, round($due - $paidAmount, 2));
                // "Refunded" = the whole pack was refunded and closed. A part
                // refunded while the pack stays open is not that.
                $refunded = $successes->isEmpty() && $refunds->isNotEmpty()
                    && (int) $user_promoter->status === UserPromoter::PROMOTER_STATUS_CLOSED;
                // Newest money row — the one the console shows details for.
                $paid = $successes->sortByDesc('id')->first() ?? $refunds->sortByDesc('id')->first();

                $user_promoter->plan_amount = $due;
                $user_promoter->plan_product = $price ? $price->product_name : null;
                $user_promoter->paid_amount = $paidAmount;
                $user_promoter->balance = $balance;
                $user_promoter->parts_count = $successes->count();
                $user_promoter->is_paid = $paidAmount > 0 && $balance !== null && $balance <= 0.009;
                $user_promoter->is_part_paid = $paidAmount > 0 && !$user_promoter->is_paid;
                $user_promoter->is_refunded = $refunded;
                // Refund is possible from the first payment until the pin is activated.
                $user_promoter->can_refund = $paidAmount > 0 && in_array(
                    (int) $user_promoter->status,
                    [UserPromoter::PIN_STATUS_PENDING, UserPromoter::PIN_STATUS_APPROVED],
                    true
                );
                // Each paid part, and whether it can be refunded on its own.
                $user_promoter->parts = $successes->sortBy('id')->values()->map(fn ($p) => [
                    'order_id'       => $p->order_id,
                    'amount'         => (float) $p->amount,
                    'paid_at'        => $p->paid_at,
                    'transaction_id' => $p->transaction_id,
                    'payment_mode'   => $p->payment_mode,
                    'is_offline'     => $p->settled_via === 'offline',
                    'refund_blocker' => $pins->partRefundBlocker($user_promoter, $p),
                ])->all();
                $user_promoter->payment = $paid ? [
                    'order_id'     => $paid->order_id,
                    'amount'       => $refunded ? (float) $refunds->sum('amount') : $paidAmount,
                    'payment_mode' => $paid->payment_mode,
                    'settled_via'  => $paid->settled_via,
                    'is_offline'   => $paid->settled_via === 'offline',
                    'reference'    => $paid->transaction_id,
                    'offline_note' => $paid->offline_note,
                    'paid_at'      => $paid->paid_at,
                    'refunded_at'      => $paid->refunded_at,
                    'refund_mode'      => $paid->refund_mode,
                    'refund_reference' => $paid->refund_reference,
                    'refund_note'      => $paid->refund_note,
                    'gateway_refund_id' => $paid->gateway_refund_id,
                    'refund_status'     => $paid->refund_status,
                ] : null;

                return $user_promoter;
            });

        // Build the response
        return response()->json([
            'success' => true,
            'message' => 'Success',
            'data' => $user_promoters,
            'stats' => $stats,
            'pageInfo' => [
                'page_size' => $page_size,
                'page_number' => $page_number,
                'total_pages' => $page_size > 0 ? ceil($total_records / $page_size) : 1,
                'total_records' => $total_records
            ]
        ], 200);
    }

    /**
     * The paid (or refunded) plan payments for each of $promoterIds, grouped
     * by request id — several when a pack is paid online in parts.
     */
    private function planPaymentsFor(array $promoterIds)
    {
        if (!$promoterIds) {
            return collect();
        }

        return PromoterPayment::whereIn('user_promoter_id', $promoterIds)
            ->whereIn('status', [PromoterPayment::STATUS_SUCCESS, PromoterPayment::STATUS_REFUNDED])
            ->where('is_deleted', 0)
            ->orderBy('id')
            ->get()
            ->groupBy('user_promoter_id');
    }

    /**
     * Excel export for the admin Pin Requests page. Mirrors index()'s filter
     * pipeline (status, level, fromdate/todate, user-relation search). No
     * pagination — the whole filtered set is exported.
     *
     * Gated on the same permission as index(). It previously had no permission
     * check at all and leaned on the level restriction to limit what a
     * sub-admin could pull; with that restriction lifted the check has to be
     * explicit, or an ungranted sub-admin could export every promoter.
     */
    public function exportExcel(Request $request)
    {
        if ($error = $this->denyIfCannotSeePinRequests()) {
            return $error;
        }

        try {
            $search_term = trim((string) $request->query('search', ''));
            $search_param = $this->safeJsonDecode($request->query('search_param', '{}'));

            $query = UserPromoter::query()->where('is_deleted', 0);


            foreach (($search_param ?? []) as $key => $value) {
                if ($value === '' || $value === null) {
                    continue;
                }
                if (!in_array($key, $this->filterable, true)) {
                    continue;
                }
                if (is_array($value)) {
                    if (!empty($value)) {
                        $query->whereIn($key, $value);
                    }
                } else {
                    if ($key === 'fromdate' || $key === 'todate') {
                        continue;
                    }
                    $query->where($key, $value);
                }
            }

            $fromDate = $search_param['fromdate'] ?? null;
            $toDate = $search_param['todate'] ?? null;
            if ($fromDate && $toDate) {
                // Whole days: the To date itself is included (a plain whereBetween
                // stopped at 00:00 of the To date and left that day out).
                $query->whereDate('created_at', '>=', $fromDate)->whereDate('created_at', '<=', $toDate);
            } elseif ($fromDate) {
                $query->whereDate('created_at', '>=', $fromDate);
            } elseif ($toDate) {
                $query->whereDate('created_at', '<=', $toDate);
            }

            if ($search_term !== '') {
                $query->whereHas('user', function ($q) use ($search_term) {
                    $q->where(function ($qq) use ($search_term) {
                        $qq->where('username', 'LIKE', '%' . $search_term . '%')
                            ->orWhere('first_name', 'LIKE', '%' . $search_term . '%')
                            ->orWhere('last_name', 'LIKE', '%' . $search_term . '%')
                            ->orWhere('mobile', 'LIKE', '%' . $search_term . '%');
                    });
                });
            }

            $rows = $query->orderBy('created_at', 'DESC')
                ->with('user')
                ->get();

            return Excel::download(
                new PinRequestExport($rows),
                'product_pack_requests_' . date('Y-m-d_H-i-s') . '.xlsx'
            );
        } catch (\Throwable $e) {
            Log::error('Pin Request export failed', ['error' => $e->getMessage()]);
            return response()->json(['success' => false, 'message' => 'Failed to export data'], 500);
        }
    }

    /**
     * Show the form for creating a new resource.
     */
    public function create()
    {
        //
    }

    /**
     * Store a newly created resource in storage.
     */
    public function store(Request $request)
    {
        try {
            // validation pending already request available check
            // Validation
            $validator = Validator::make($request->all(), [
                'level' => 'required|integer|min:0|max:4',

            ], $this->messages);

            if ($validator->fails()) {
                return response()->json(['errors' => $validator->errors()], 422);
            }
            $authId = Auth::id();

            // An already-issued pin that was never activated blocks a new
            // request. It used to not: only a status-0 row was checked, so a
            // user holding an un-activated pin could open a SECOND cycle. The
            // old row keeps its pin forever (requests are only ever closed by
            // an admin), so the app then showed that stale pin as
            // ready to activate the moment the new term was accepted — looking
            // exactly like a pin had been generated without the admin.
            $awaitingActivation = UserPromoter::where('user_id', $authId)
                ->where('status', UserPromoter::PIN_STATUS_APPROVED)
                ->where('is_deleted', 0)
                ->first();
            if ($awaitingActivation) {
                return response()->json([
                    'success' => false,
                    'message' => 'You already have a pin waiting to be activated. Activate it before requesting another upgrade.',
                    'data' => $awaitingActivation,
                ], 400);
            }

            $promoter = UserPromoter::where('status',0)->where('is_deleted',0)->where('user_id',$authId)->first();
            if(empty($promoter)){
            DB::beginTransaction();
            $promoter = new UserPromoter();
            $promoter->user_id = $authId;
            $promoter->level = $request->level;
            $promoter->status = UserPromoter::PIN_STATUS_PENDING;
            $promoter->created_by = $authId;
            $promoter->updated_by = $authId;
            $promoter->save();
            // confirm to enable
            $user = User::find($authId);
            // $user->current_promoter_level = $promoter->level;
            // Terms are raised the instant the request is made — no admin
            // action and no waiting period. The user lands on the acceptance
            // screen as soon as their pin page refreshes.
            $user->promoter_status = User::PROMOTER_STATUS_SHOW_TERM;
            $user->save();
            DB::commit();
            }

            return response()->json([
                'success' => true,
                'message' => 'User Promoter created successfully',
                'data' => $promoter,
            ], 200);
        
        } catch (\Throwable $e) {
            DB::rollBack();
            Log::error('UserPromoter store failed', ['error' => $e->getMessage()]);
            return response()->json(['success' => false, 'message' => 'Something went wrong'], 500);
        }
    }


    /**
     * Display the specified resource.
     */
    public function show(string $id)
    {
        //
    }

    /**
     * Show the form for editing the specified resource.
     */
    public function edit(string $id)
    {
        //
    }

    /**
     * Update the specified resource in storage.
     */
    public function update(Request $request, string $id)
    {
        //
    }

    /**
     * Remove the specified resource from storage.
     */
    public function destroy(string $id)
    {
        //
    }
    public function termRaised(Request $request)
    {
        $promoter = UserPromoter::find($request->id);

        if (!$promoter || $promoter->is_deleted) {
            return response()->json(['success' => false, 'message' => 'Not found'], 400);
        }

        $user = User::find($promoter->user_id);
        $user->promoter_status = User::PROMOTER_STATUS_SHOW_TERM;
        $user->save();

        return response()->json([
            'success' => true,
            'message' => 'Term Raised successfully',
        ], 200);
    }

    public function termrAccepted(Request $request)
    {
        $promoter = UserPromoter::find($request->id);

        if (!$promoter || $promoter->is_deleted) {
            return response()->json(['success' => false, 'message' => 'Not found'], 400);
        }

        $user = User::find($promoter->user_id);
        $user->promoter_status = User::PROMOTER_STATUS_ACCEPTED_TERM;
        $user->save();

        return response()->json([
            'success' => true,
            'message' => 'Term Accepted successfully',
        ], 200);
    }

    /**
     * Issue the activation pin for a request (admin action).
     *
     * The pin comes with the product pack the promoter buys, so an unpaid
     * request is refused. Online payments never reach here — they issue the
     * pin themselves the moment the gateway confirms them (PaymentSettlement).
     * What reaches here is a promoter who paid offline: an admin records that
     * payment (PromoterPaymentController::recordOffline), then presses this.
     */
    public function generatePin(Request $request, PromoterPinService $pins)
    {
        $promoter = UserPromoter::find($request->id);

        if (!$promoter || $promoter->is_deleted) {
            return response()->json(['success' => false, 'message' => 'Not found'], 400);
        }

        if (!$pins->isPaid((int) $promoter->id)) {
            return response()->json([
                'success' => false,
                'message' => 'This request has not been paid yet. Record the payment first, then generate the pin.',
                'payment_required' => true,
            ], 400);
        }

        $promoter = $pins->generate($promoter, Auth::id());

        return response()->json([
            'success' => true,
            'message' => 'PIN generated successfully',
            'data' => $promoter,
        ], 200);
    }
    public function pinRejected(Request $request, PromoterPinService $pins)
    {

        $promoter = UserPromoter::find($request->id);
        if (!$promoter || $promoter->is_deleted) {
            return response()->json(['success' => false, 'message' => 'Not found'], 400);
        }

        // Rejecting a paid request would keep the promoter's money and give
        // them nothing. Refund first (or generate the pin instead).
        if ($pins->hasMoneyInFlight((int) $promoter->id)) {
            return response()->json([
                'success' => false,
                'message' => 'This request has a payment (paid, or in progress in the last 24 hours). Generate the pin, or refund the payment before rejecting.',
            ], 400);
        }

        $promoter->status = UserPromoter::PIN_STATUS_REJECTED;
        $promoter->updated_by = Auth::id();
        $promoter->save();
        $user = User::find($promoter->user_id);
        $user->promoter_status = ($user->current_promoter_level === null) ? null : 4;
        $user->save();
        return response()->json([
            'success' => true,
            'message' => 'PIN rejected successfully',
            'data' => $promoter,
        ], 200);
    }
    /**
     * Activate promoter plan using PIN (user action).
     */
    public function activatePin(Request $request)
    {

        $validator = Validator::make($request->all(), [
            'pin' => 'required|string',
            'gift_delivery_type' => 'required|integer|in:1,2',
            'gift_delivery_address' => 'nullable|string|max:500',
            'wh_number' => 'nullable|max:50',

        ], $this->messages);
        // pending
        // after 25 days 
        //igf gift_delivery_type ==1 date :address
        // auth user =10
        // refer parent user =2

        // scratch card for 2
        // 2= promoter level
        // // auth user activate level(0,1,2,3,4) <= parent user user level 1
        // how many refers based to get range
        // scratch assign
        // copy to duba

        $auth_user_id = Auth::id();
        if ($validator->fails()) {
            return response()->json(['errors' => $validator->errors()], 422);
        }
        $promoter = UserPromoter::where('id', $request->id)
            ->where('user_id', $auth_user_id)
            ->first();

        if (!$promoter) {
            return response()->json(['success' => false, 'message' => 'Promoter not found'], 400);
        }

        if ($promoter->pin !== $request->pin || $promoter->status != UserPromoter::PIN_STATUS_APPROVED) {
            return response()->json(['success' => false, 'message' => 'Invalid PIN or not approved'], 400);
        }

        // Box (product) allocation chosen at activation. Auto levels (0/1/2)
        // get a fixed default; manual levels (3/4) must pick a valid quantity
        // within the remaining cap. Validate before mutating so an invalid
        // choice never leaves a half-activated state.
        $boxLevel = (int) $promoter->level;
        $boxRules = PromoterBoxRequest::rulesForLevel($boxLevel);
        $boxQuantity = 0;
        if ($boxRules) {
            if (!empty($boxRules['auto'])) {
                $boxQuantity = (int) $boxRules['default'];
            } elseif ($request->filled('box_quantity')) {
                // Manual level (3/4): validate the chosen quantity when sent.
                $boxOptions = PromoterBoxRequest::selectableOptions($promoter->user_id, $boxLevel);
                $boxQuantity = (int) $request->box_quantity;
                if (!in_array($boxQuantity, $boxOptions, true)) {
                    return response()->json([
                        'success' => false,
                        'message' => 'Please choose a valid box quantity (' . implode('/', $boxOptions) . ').',
                    ], 400);
                }
            }
            // Manual level with no quantity sent: skip box creation here; the
            // user can request boxes later via the dedicated action. Keeps
            // activation working even if a client hasn't shipped the picker yet.
        }

        // Claim the pin atomically. A refund locks this row and voids the pin,
        // so a refund and an activation racing each other can't both win.
        $claimed = UserPromoter::whereKey($promoter->id)
            ->where('status', UserPromoter::PIN_STATUS_APPROVED)
            ->where('pin', $request->pin)
            ->update(['status' => UserPromoter::PIN_STATUS_ACTIVATED]);
        if (!$claimed) {
            return response()->json(['success' => false, 'message' => 'Invalid PIN or not approved'], 400);
        }

        $promoter->status = UserPromoter::PIN_STATUS_ACTIVATED;
        $promoter->gift_delivery_type = $request->gift_delivery_type;
        $promoter->direct_pick_date = $request->direct_pick_date;
        $promoter->gift_delivery_address = $request->gift_delivery_address;
        $promoter->wh_number = $request->wh_number;
        $promoter->activated_at = now();
        $promoter->updated_by = $auth_user_id;
        $promoter->save();
        $user = User::find($promoter->user_id);
        $user->current_promoter_level = $promoter->level;
        $user->promoter_status = User::PROMOTER_STATUS_ACTIVATED;
        $user->promoter_activated_at = now();
        $user->save();

        // Offer module: this upgrade earns "own" points for the user and
        // "referral" points for their direct referrer. Silently no-ops unless
        // an offer is active and its start datetime has passed, and never
        // throws — activation must not depend on the offer module.
        OfferPoint::awardForUpgrade($user, (int) $promoter->level, $promoter->id);

        // First box allocation for this activation, recorded as "Requested".
        // Wrapped so a box failure never breaks the (already saved) activation.
        if ($boxQuantity > 0) {
            try {
                $box = new PromoterBoxRequest();
                $box->user_id = $promoter->user_id;
                $box->user_promoter_id = $promoter->id;
                $box->level = $boxLevel;
                $box->quantity = $boxQuantity;
                $box->delivery_type = $request->gift_delivery_type;
                $box->delivery_address = $request->gift_delivery_address;
                $box->pickup_date = $request->direct_pick_date ?: null;
                $box->contact_number = $request->wh_number;
                $box->status = PromoterBoxRequest::STATUS_REQUESTED;
                $box->requested_at = now();
                $box->created_by = $auth_user_id;
                $box->updated_by = $auth_user_id;
                $box->save();
            } catch (\Throwable $e) {
                Log::error('Box auto-create on activation failed', ['promoter_id' => $promoter->id, 'error' => $e->getMessage()]);
            }
        }

        // ── Scratch card distribution: 7-level referral chain + admin (L7) ──
        // Walk up the referral chain up to 7 levels. Each ancestor at depth D
        // gets a cashback amount drawn at random from the pool configured for
        // (promotor_level = activating level, level = D) — only if that
        // ancestor is at a promoter level >= the activating user's level (the
        // existing ">=" rule). A non-qualifying ancestor is skipped while the
        // walk continues upward.
        //
        // Level 7 also drives the admin commission: every additional-scratch-
        // referral (is_all_user) user gets a Level 7 draw of their own.
        //
        // Wrapped so a scratch failure never breaks the already-saved activation.
        try {
            $activatingLevel = (int) $user->current_promoter_level;
            // depth => ReferralScratchLevel|null, so the config is read once
            // per depth even though the amount is drawn once per card.
            $scratchLevelCache = [];

            $uplineUser = $user;
            for ($depth = 1; $depth <= 7; $depth++) {
                if (empty($uplineUser->referred_by)) {
                    break; // no further upline
                }
                $uplineUser = User::find($uplineUser->referred_by);
                if (!$uplineUser) {
                    break;
                }

                // ">=" rule: ancestor must be at or above the activating level.
                if ($uplineUser->current_promoter_level === null
                    || (int) $uplineUser->current_promoter_level < $activatingLevel) {
                    continue;
                }

                // Cashback for (promotor_level, level = depth). No ranges.
                // The combination holds a POOL of amounts; each card draws one
                // at random, so two ancestors at the same depth can win
                // different amounts. Falls back to the single legacy amount
                // when no pool is configured. Cached per depth so the same
                // combination is not re-queried on every activation loop.
                if (!array_key_exists($depth, $scratchLevelCache)) {
                    $scratchLevelCache[$depth] = ReferralScratchLevel::with('amounts')
                        ->where('promotor_level', $activatingLevel)
                        ->where('level', $depth)
                        ->where('is_active', 1)
                        ->where('is_deleted', 0)
                        ->first();
                }
                $scratch_level = $scratchLevelCache[$depth];
                $reward = $scratch_level ? $scratch_level->pickAmount() : null;
                if (!$reward) {
                    continue;
                }

                $scratchCard = new ScratchCard();
                $scratchCard->user_id = $uplineUser->id;
                $scratchCard->child_id = $user->id;
                $scratchCard->is_copy = 0;
                $scratchCard->is_scratched = 0;
                $scratchCard->amount = $reward['amount'];
                $scratchCard->notification_msg = 'from ' . $user->username . ' upgraded to ' . $user->current_promoter_level;
                $scratchCard->msg = $reward['msg'];
                $scratchCard->created_by = $auth_user_id;
                $scratchCard->updated_by = $auth_user_id;
                $scratchCard->save();
            }

            // Admin commission — a Level 7 draw for every additional-scratch-
            // referral (is_all_user) recipient. array_key_exists, not ??, so a
            // cached "no config at depth 7" is not re-queried.
            if (!array_key_exists(7, $scratchLevelCache)) {
                $scratchLevelCache[7] = ReferralScratchLevel::with('amounts')
                    ->where('promotor_level', $activatingLevel)
                    ->where('level', 7)
                    ->where('is_active', 1)
                    ->where('is_deleted', 0)
                    ->first();
            }
            $admin_scratch_level = $scratchLevelCache[7];
            if ($admin_scratch_level) {
                $admin_recipients = AdditionalScratchReferral::where('is_active', 1)
                    ->where('is_all_user', 1)
                    ->where('is_deleted', 0)
                    ->get();
                foreach ($admin_recipients as $recipient) {
                    // Drawn per recipient, not once for the batch — each
                    // admin card is its own scratch card.
                    $admin_reward = $admin_scratch_level->pickAmount();
                    if (!$admin_reward) {
                        continue;
                    }

                    $scratchCard = new ScratchCard();
                    $scratchCard->user_id = $recipient->userid;
                    $scratchCard->child_id = $user->id;
                    $scratchCard->is_copy = 1;
                    $scratchCard->is_scratched = 0;
                    $scratchCard->amount = $admin_reward['amount'];
                    $scratchCard->notification_msg = 'admin commission from ' . $user->username . ' upgraded to ' . $user->current_promoter_level;
                    $scratchCard->msg = $admin_reward['msg'];
                    $scratchCard->created_by = $auth_user_id;
                    $scratchCard->updated_by = $auth_user_id;
                    $scratchCard->save();
                }
            }
        } catch (\Throwable $e) {
            Log::error('Scratch distribution on activation failed', [
                'user_id' => $user->id,
                'error' => $e->getMessage(),
            ]);
        }

        return response()->json([
            'success' => true,
            'message' => 'Promoter plan activated',
            'data' => $promoter,
        ], 200);
    }
    /**
     * Get all promoters for the authenticated user, latest first
     */
    public function userPromotersList()
    {
        $userId = Auth::id();

        // Per-user safety net: the traffic-driven maintenance middleware also
        // applies these ~once a minute, but running them here (scoped to this
        // user) gives the waiting user instant accuracy on their own pin page.
        // Raise the term if it has been pending > 10 minutes. Idempotent.
        // (Requests are never auto-rejected: a pending request stays open
        // until it is paid and its pin issued, or an admin rejects it.)
        UserPromoter::autoRaiseDueTerms(0, $userId);

        $promoters = UserPromoter::with('user')
            ->where('user_id', $userId)
            ->where('is_deleted', 0)
            ->orderBy('created_at', 'desc')
            // Tiebreak on id. Two cycles created in the same second otherwise
            // come back in whatever order the database feels like, and the app
            // treats the first row as "the current request" — so without this
            // it can show an older cycle as the live one.
            ->orderBy('id', 'desc')
            ->get();

        return response()->json([
            'success' => true,
            'message' => 'User promoters list',
            'data' => $promoters
        ], 200);
    }
    public function getScratchCards()
    {
        $userId = Auth::id();

        $scratchCards = ScratchCard::with('user')
            ->where('user_id', $userId)
            ->where('is_deleted', 0)
            ->orderBy('id', 'desc')
            ->get();

        return response()->json([
            'success' => true,
            'message' => 'User scratch cards list',
            'data' => $scratchCards
        ], 200);
    }
    public function scratchedStatusUpdate(Request $request)
    {
        $userId = Auth::id();

        $scratchCard = ScratchCard::find($request->scratch_card_id);
        if (!$scratchCard || $scratchCard->user_id != $userId || $scratchCard->is_scratched == 1) {
            return response()->json([
                'success' => false,
                'message' => 'Scratch card not found or already scratched',
            ], 404);
        }
        $scratchCard->is_scratched =1;
        $scratchCard->save();
            // saving earning history
        $saving_earning_history = new EarningHistory();
        $saving_earning_history->user_id = $userId;
        $saving_earning_history->amount = $scratchCard->amount;
        $saving_earning_history->earning_date = today();
        $saving_earning_history->earning_type = EarningHistory::EARNING_TYPE_SCRATCH_EARNING;
        $saving_earning_history->description = $scratchCard->notification_msg;
        $saving_earning_history->earning_status = 1;
        $saving_earning_history->save();
        $user = User::find($scratchCard->user_id);
        $user->scratch_total_earning += $scratchCard->amount;
        $user->save();

        return response()->json([
            'success' => true,
            'message' => 'Scratch card scratched successfully',
            'data' => $scratchCard
        ], 200);
    }
}
