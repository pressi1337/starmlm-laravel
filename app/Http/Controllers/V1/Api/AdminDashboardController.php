<?php

namespace App\Http\Controllers\V1\Api;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Models\UserPromoter;
use App\Models\DailyVideo;
use App\Models\PromotionVideo;
use App\Models\YoutubeChannel;
use App\Models\TrainingVideo;
use App\Models\PromoterPayment;
use App\Models\PromoterBoxRequest;
use App\Models\Suggestion;
use App\Models\WithdrawRequest;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Log;

class AdminDashboardController extends Controller
{
    public function index(Request $request)
    {
        try {
            // Last 3 users with role 2 (ROLE_USER) in descending ID order
            $recentUsers = User::where('role', User::ROLE_USER)
                ->where('is_deleted', 0)
                ->orderBy('id', 'desc')
                ->limit(3)
                ->get(['id', 'username', 'customer_id', 'email', 'created_at']);

            // Total counts
            $totalDailyVideos = DailyVideo::where('is_deleted', 0)->count();
            $totalPromotionVideos = PromotionVideo::where('is_deleted', 0)->count();
            $totalYoutubeChannels = YoutubeChannel::where('is_deleted', 0)->count();
            $totalTrainingVideos = TrainingVideo::where('is_deleted', 0)->count();

            // User management data
            $totalUsers = User::where('role', User::ROLE_USER)->where('is_deleted', 0)->count();
            $totalActiveUsers = User::where('role', User::ROLE_USER)
                ->where('is_deleted', 0)
                ->where('is_active', 1)
                ->count();
            $newUsersToday = User::where('role', User::ROLE_USER)
                ->where('is_deleted', 0)
                ->whereDate('created_at', today())
                ->count();
            $newUsersThisMonth = User::where('role', User::ROLE_USER)
                ->where('is_deleted', 0)
                ->whereMonth('created_at', now()->month)
                ->whereYear('created_at', now()->year)
                ->count();

            // Promoter status counts (assuming UserPromoter model has status field)
            $pendingPromoters = UserPromoter::where('is_deleted', 0)
                ->where('status', UserPromoter::PIN_STATUS_PENDING)
                ->count();
            $approvedPromoters = UserPromoter::where('is_deleted', 0)
                ->where('status', UserPromoter::PIN_STATUS_APPROVED)
                ->count();
            $activatedPromoters = UserPromoter::where('is_deleted', 0)
                ->where('status', UserPromoter::PIN_STATUS_ACTIVATED)
                ->count();
            $rejectedPromoters = UserPromoter::where('is_deleted', 0)
                ->where('status', UserPromoter::PIN_STATUS_REJECTED)
                ->count();

            $data = [
                'recent_users' => $recentUsers,
                'total_daily_videos' => $totalDailyVideos,
                'total_promotion_videos' => $totalPromotionVideos,
                'total_youtube_channels' => $totalYoutubeChannels,
                'total_training_videos' => $totalTrainingVideos,
                'total_users' => $totalUsers,
                'total_active_users' => $totalActiveUsers,
                'new_users_today' => $newUsersToday,
                'new_users_this_month' => $newUsersThisMonth,
                'pending_promoters' => $pendingPromoters,
                'approved_promoters' => $approvedPromoters,
                'activated_promoters' => $activatedPromoters,
                'rejected_promoters' => $rejectedPromoters,
                // "Today at a glance" — added for the dashboard cards. Kept
                // separate so a problem here never breaks the fields above.
                'overview' => $this->overview(),
            ];

            return response()->json([
                'success' => true,
                'message' => 'Admin dashboard data retrieved successfully',
                'data' => $data,
            ], 200);
        } catch (\Throwable $e) {
            Log::error('Admin dashboard API failed', ['error' => $e->getMessage(), 'trace' => $e->getTraceAsString()]);
            return response()->json(['message' => 'Something went wrong', 'status' => 500], 500);
        }
    }

    /**
     * Figures an admin acts on today. Each block is computed on its own and
     * falls back to null on error, so one failing count never hides the rest.
     * The page shows each block only to admins allowed to see that area.
     */
    private function overview(): array
    {
        // A sub-admin only gets the blocks for areas they are allowed into;
        // a super-admin gets all of them.
        $actor = Auth::user();
        $allowed = fn (string $perm) => !$actor || (int) $actor->role !== User::ROLE_SUB_ADMIN
            || $actor->hasAdminPermission($perm);

        $safe = function (callable $fn) {
            try {
                return $fn();
            } catch (\Throwable $e) {
                Log::warning('Dashboard overview block failed', ['error' => $e->getMessage()]);
                return null;
            }
        };

        return [
            'payments' => !$allowed('pin_requests') ? null : $safe(function () {
                $paid = fn () => PromoterPayment::where('is_deleted', 0)->where('status', PromoterPayment::STATUS_SUCCESS);
                return [
                    'today_amount' => (float) $paid()->whereDate('paid_at', today())->sum('amount'),
                    'today_count'  => $paid()->whereDate('paid_at', today())->count(),
                    'month_amount' => (float) $paid()->whereYear('paid_at', now()->year)->whereMonth('paid_at', now()->month)->sum('amount'),
                    'recent'       => $paid()->with('user:id,username,first_name,last_name')
                        ->orderByDesc('paid_at')->limit(5)
                        ->get(['id', 'user_id', 'level', 'order_id', 'amount', 'payment_mode', 'settled_via', 'paid_at'])
                        ->map(fn ($p) => [
                            'order_id'   => $p->order_id,
                            'amount'     => (float) $p->amount,
                            'mode'       => $p->settled_via === 'offline' ? 'Cash / offline' : ($p->payment_mode ?: 'Online'),
                            'paid_at'    => optional($p->paid_at)->format('Y-m-d H:i:s'),
                            'username'   => $p->user->username ?? null,
                            'name'       => trim(($p->user->first_name ?? '') . ' ' . ($p->user->last_name ?? '')),
                        ])->values(),
                ];
            }),
            'packs' => !$allowed('pin_requests') ? null : $safe(fn () => [
                'pending'        => UserPromoter::where('is_deleted', 0)->where('status', UserPromoter::PIN_STATUS_PENDING)->count(),
                'cash_requests'  => UserPromoter::where('is_deleted', 0)->where('status', UserPromoter::PIN_STATUS_PENDING)
                    ->where('payment_choice', UserPromoter::PAYMENT_CHOICE_CASH)->count(),
                'requested_today'=> UserPromoter::where('is_deleted', 0)->whereDate('created_at', today())->count(),
                'activated_today'=> UserPromoter::where('is_deleted', 0)->whereDate('activated_at', today())->count(),
            ]),
            'deliveries' => !$allowed('plan_product') ? null : $safe(fn () => [
                'to_dispatch'  => PromoterBoxRequest::where('is_deleted', 0)->where('status', PromoterBoxRequest::STATUS_REQUESTED)->count(),
                'in_transit'   => PromoterBoxRequest::where('is_deleted', 0)->where('status', PromoterBoxRequest::STATUS_SENT)->count(),
                'not_received' => PromoterBoxRequest::where('is_deleted', 0)->where('status', PromoterBoxRequest::STATUS_NOT_RECEIVED)->count(),
            ]),
            'withdrawals' => !$allowed('withdraw_requests') ? null : $safe(fn () => [
                'pending_count'  => WithdrawRequest::where('is_deleted', 0)->where('status', WithdrawRequest::STATUS_PENDING)->count(),
                'pending_amount' => (float) WithdrawRequest::where('is_deleted', 0)->where('status', WithdrawRequest::STATUS_PENDING)->sum('amount'),
            ]),
            'suggestions' => !$allowed('suggestions') ? null : $safe(fn () => [
                'unread' => Suggestion::where('is_deleted', 0)->where('is_read', 0)->count(),
            ]),
        ];
    }
}
