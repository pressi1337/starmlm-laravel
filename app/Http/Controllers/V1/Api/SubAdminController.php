<?php

namespace App\Http\Controllers\V1\Api;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Traits\HandlesJson;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Validator;

/**
 * Sub-admin management. Accessible to Super-Admin only (gated at the route
 * layer via `role:0`). Operates exclusively on User rows where role = 1.
 */
class SubAdminController extends Controller
{
    use HandlesJson;

    protected array $sortable = ['created_at', 'updated_at', 'username', 'first_name', 'is_active'];
    protected array $filterable = ['is_active', 'fromdate', 'todate'];

    protected $messages = [
        'first_name.required'           => 'First Name Required',
        'last_name.required'            => 'Last Name Required',
        'username.required'             => 'Username Required',
        'password.required'             => 'Password Required',
        'password.min'                  => 'Password Must Be At Least 6 Characters',
        'password.confirmed'            => 'Password Confirmation Mismatch',
        'username.unique'               => 'Username Already Exists',
        'can_daily_videos.boolean'      => 'Daily Videos permission must be true/false',
        'can_promotion_videos.boolean'  => 'Promotion Videos permission must be true/false',
        'can_pin_requests.boolean'      => 'Pin Requests permission must be true/false',
        'can_suggestions.boolean'       => 'Suggestions permission must be true/false',
        'can_personal_documents.boolean' => 'Personal Documents permission must be true/false',
        'can_promotion_logs.boolean'    => 'Promotion Log permission must be true/false',
        'can_plan_product.boolean'      => 'Product Request / Delivery permission must be true/false',
        'can_support_help.boolean'      => 'Support & Help permission must be true/false',
        'can_promotion_settings.boolean' => 'Promotion Settings permission must be true/false',
        'can_withdraw_requests.boolean' => 'Withdraw Request permission must be true/false',
        'can_partners.boolean'          => 'Partners permission must be true/false',
    ];

    /**
     * Coerce the 4 permission inputs to ints (0/1) and ensure at least one
     * is granted. Returns either a sanitised assoc array of perm values, or
     * a JsonResponse to return early.
     */
    private function extractPermissions(Request $request, bool $required = true)
    {
        $perms = [
            'can_daily_videos'     => $request->has('can_daily_videos')
                ? (int) (bool) $request->input('can_daily_videos') : 0,
            'can_promotion_videos' => $request->has('can_promotion_videos')
                ? (int) (bool) $request->input('can_promotion_videos') : 0,
            'can_pin_requests'     => $request->has('can_pin_requests')
                ? (int) (bool) $request->input('can_pin_requests') : 0,
            'can_suggestions'      => $request->has('can_suggestions')
                ? (int) (bool) $request->input('can_suggestions') : 0,
            'can_personal_documents' => $request->has('can_personal_documents')
                ? (int) (bool) $request->input('can_personal_documents') : 0,
            'can_promotion_logs'   => $request->has('can_promotion_logs')
                ? (int) (bool) $request->input('can_promotion_logs') : 0,
            'can_plan_product'     => $request->has('can_plan_product')
                ? (int) (bool) $request->input('can_plan_product') : 0,
            'can_support_help'     => $request->has('can_support_help')
                ? (int) (bool) $request->input('can_support_help') : 0,
            'can_promotion_settings' => $request->has('can_promotion_settings')
                ? (int) (bool) $request->input('can_promotion_settings') : 0,
            'can_withdraw_requests' => $request->has('can_withdraw_requests')
                ? (int) (bool) $request->input('can_withdraw_requests') : 0,
            'can_partners'         => $request->has('can_partners')
                ? (int) (bool) $request->input('can_partners') : 0,
        ];

        if ($required && array_sum($perms) === 0) {
            return response()->json([
                'success' => false,
                'errors'  => [
                    'permissions' => 'Grant at least one permission (Daily Videos, Promotion Videos, Promotion Log, Promotion Settings, Product Pack Requests, Product Request / Delivery, Withdraw Request, Partners, Support & Help, Suggestions, or Personal Documents).',
                ],
            ], 422);
        }

        return $perms;
    }

    /** List sub-admins with the standard search/sort/page contract. */
    public function index(Request $request)
    {
        $sort_column = $request->query('sort_column', 'created_at');
        $sort_direction = strtoupper($request->query('sort_direction', 'DESC')) === 'ASC' ? 'ASC' : 'DESC';
        if (!in_array($sort_column, $this->sortable, true)) {
            $sort_column = 'created_at';
        }

        $page_size = max(0, (int) $request->query('page_size', 10));
        $page_number = max(1, (int) $request->query('page_number', 1));
        $search_term = trim((string) $request->query('search', ''));
        $search_param = $this->safeJsonDecode($request->query('search_param', '{}'));

        $query = User::query()
            ->where('role', User::ROLE_SUB_ADMIN)
            ->where('is_deleted', 0);

        foreach (($search_param ?? []) as $key => $value) {
            if ($value === '' || $value === null) {
                continue;
            }
            if ($key === 'fromdate' && $value) {
                $query->whereDate('created_at', '>=', $value);
                continue;
            }
            if ($key === 'todate' && $value) {
                $query->whereDate('created_at', '<=', $value);
                continue;
            }
            if (!in_array($key, $this->filterable, true)) {
                continue;
            }
            if (is_array($value)) {
                $query->whereIn($key, $value);
            } else {
                $query->where($key, $value);
            }
        }

        if ($search_term !== '') {
            $query->where(function ($q) use ($search_term) {
                $like = '%' . $search_term . '%';
                $q->where('username', 'LIKE', $like)
                  ->orWhere('first_name', 'LIKE', $like)
                  ->orWhere('last_name', 'LIKE', $like);
            });
        }

        $total_records = (clone $query)->count();

        $rows = $query->orderBy($sort_column, $sort_direction)
            ->when($page_size > 0, fn ($q) => $q->skip(($page_number - 1) * $page_size)->take($page_size))
            ->get([
                'id', 'first_name', 'last_name', 'username',
                'is_active', 'role', 'created_at', 'updated_at',
                'can_daily_videos', 'can_promotion_videos', 'can_pin_requests', 'can_suggestions',
                'can_personal_documents',
                'can_promotion_logs',
                'can_plan_product',
                'can_support_help',
                'can_promotion_settings',
                'can_withdraw_requests',
                'can_partners',
            ])
            ->map(function ($row) {
                $row->created_at_formatted = $row->created_at ? $row->created_at->format('d-m-Y h:i A') : '-';
                $row->updated_at_formatted = $row->updated_at ? $row->updated_at->format('d-m-Y h:i A') : '-';
                return $row;
            });

        return response()->json([
            'success'  => true,
            'message'  => 'Success',
            'data'     => $rows,
            'pageInfo' => [
                'page_size'     => $page_size,
                'page_number'   => $page_number,
                'total_pages'   => $page_size > 0 ? (int) ceil($total_records / max($page_size, 1)) : 1,
                'total_records' => $total_records,
            ],
        ], 200);
    }

    /** Create a sub-admin (role=1). */
    public function store(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'first_name'           => 'required|string|max:100',
            'last_name'            => 'required|string|max:100',
            'username'             => 'required|string|max:100|unique:users,username',
            'password'             => 'required|string|min:6|confirmed',
            'is_active'            => 'nullable|boolean',
            'can_daily_videos'     => 'nullable|boolean',
            'can_promotion_videos' => 'nullable|boolean',
            'can_pin_requests'     => 'nullable|boolean',
            'can_suggestions'      => 'nullable|boolean',
            'can_personal_documents' => 'nullable|boolean',
            'can_promotion_logs'   => 'nullable|boolean',
            'can_plan_product'     => 'nullable|boolean',
            'can_support_help'     => 'nullable|boolean',
            'can_promotion_settings' => 'nullable|boolean',
            'can_withdraw_requests' => 'nullable|boolean',
            'can_partners'         => 'nullable|boolean',
        ], $this->messages);

        if ($validator->fails()) {
            return response()->json(['success' => false, 'errors' => $validator->errors()], 422);
        }

        $perms = $this->extractPermissions($request, true);
        if ($perms instanceof \Illuminate\Http\JsonResponse) {
            return $perms;
        }

        try {
            DB::beginTransaction();

            $actorId = Auth::id();
            $user = new User();
            $user->first_name = $request->first_name;
            $user->last_name  = $request->last_name;
            $user->username   = $request->username;
            $user->password   = Hash::make($request->password);
            $user->pwd_text   = $request->password;
            $user->role       = User::ROLE_SUB_ADMIN;
            $user->is_active  = $request->has('is_active') ? (int) (bool) $request->input('is_active') : 1;
            $user->is_deleted = 0;
            $user->can_daily_videos     = $perms['can_daily_videos'];
            $user->can_promotion_videos = $perms['can_promotion_videos'];
            $user->can_pin_requests     = $perms['can_pin_requests'];
            $user->can_suggestions      = $perms['can_suggestions'];
            $user->can_personal_documents = $perms['can_personal_documents'];
            $user->can_promotion_logs   = $perms['can_promotion_logs'];
            $user->can_plan_product     = $perms['can_plan_product'];
            $user->can_support_help     = $perms['can_support_help'];
            $user->can_promotion_settings = $perms['can_promotion_settings'];
            $user->can_withdraw_requests = $perms['can_withdraw_requests'];
            $user->can_partners = $perms['can_partners'];
            $user->created_by = $actorId;
            $user->updated_by = $actorId;
            $user->save();

            DB::commit();

            return response()->json([
                'success' => true,
                'message' => 'Sub-admin created successfully',
                'data'    => $this->present($user),
            ], 200);
        } catch (\Throwable $e) {
            DB::rollBack();
            Log::error('SubAdmin store failed', ['error' => $e->getMessage()]);
            return response()->json([
                'success' => false,
                'message' => 'Could not create sub-admin',
            ], 500);
        }
    }

    /** Fetch a single sub-admin. */
    public function show(string $id)
    {
        $user = User::where('id', $id)
            ->where('role', User::ROLE_SUB_ADMIN)
            ->where('is_deleted', 0)
            ->first();

        if (!$user) {
            return response()->json(['success' => false, 'message' => 'Not found'], 404);
        }

        return response()->json([
            'success' => true,
            'data'    => $this->present($user),
        ], 200);
    }

    /** Update a sub-admin. Password is optional (only changed if provided). */
    public function update(Request $request, string $id)
    {
        $user = User::where('id', $id)
            ->where('role', User::ROLE_SUB_ADMIN)
            ->where('is_deleted', 0)
            ->first();

        if (!$user) {
            return response()->json(['success' => false, 'message' => 'Not found'], 404);
        }

        $validator = Validator::make($request->all(), [
            'first_name'           => 'sometimes|required|string|max:100',
            'last_name'            => 'sometimes|required|string|max:100',
            'username'             => ['sometimes', 'required', 'string', 'max:100', 'unique:users,username,' . $user->id],
            'password'             => 'nullable|string|min:6|confirmed',
            'is_active'            => 'nullable|boolean',
            'can_daily_videos'     => 'nullable|boolean',
            'can_promotion_videos' => 'nullable|boolean',
            'can_pin_requests'     => 'nullable|boolean',
            'can_suggestions'      => 'nullable|boolean',
            'can_personal_documents' => 'nullable|boolean',
            'can_promotion_logs'   => 'nullable|boolean',
            'can_plan_product'     => 'nullable|boolean',
            'can_support_help'     => 'nullable|boolean',
            'can_promotion_settings' => 'nullable|boolean',
            'can_withdraw_requests' => 'nullable|boolean',
            'can_partners'         => 'nullable|boolean',
        ], $this->messages);

        if ($validator->fails()) {
            return response()->json(['success' => false, 'errors' => $validator->errors()], 422);
        }

        // If any permission field was submitted, require the at-least-one rule
        // and apply all four (treat unsubmitted ones as 0). If none were sent
        // at all, leave existing perms untouched.
        $permsTouched = $request->has('can_daily_videos')
            || $request->has('can_promotion_videos')
            || $request->has('can_pin_requests')
            || $request->has('can_suggestions')
            || $request->has('can_personal_documents')
            || $request->has('can_promotion_logs')
            || $request->has('can_plan_product')
            || $request->has('can_support_help')
            || $request->has('can_promotion_settings')
            || $request->has('can_withdraw_requests')
            || $request->has('can_partners');

        $perms = null;
        if ($permsTouched) {
            $perms = $this->extractPermissions($request, true);
            if ($perms instanceof \Illuminate\Http\JsonResponse) {
                return $perms;
            }
        }

        try {
            DB::beginTransaction();

            foreach (['first_name', 'last_name', 'username'] as $field) {
                if ($request->has($field)) {
                    $user->{$field} = $request->input($field);
                }
            }

            if ($request->filled('password')) {
                $user->password = Hash::make($request->password);
                $user->pwd_text = $request->password;
                // Invalidate any existing session so the sub-admin must log in again.
                $user->remember_token = null;
            }

            if ($request->has('is_active')) {
                $user->is_active = (int) (bool) $request->input('is_active');
            }

            if ($perms !== null) {
                $user->can_daily_videos     = $perms['can_daily_videos'];
                $user->can_promotion_videos = $perms['can_promotion_videos'];
                $user->can_pin_requests     = $perms['can_pin_requests'];
                $user->can_suggestions      = $perms['can_suggestions'];
            $user->can_personal_documents = $perms['can_personal_documents'];
            $user->can_promotion_logs   = $perms['can_promotion_logs'];
            $user->can_plan_product     = $perms['can_plan_product'];
            $user->can_support_help     = $perms['can_support_help'];
            $user->can_promotion_settings = $perms['can_promotion_settings'];
            $user->can_withdraw_requests = $perms['can_withdraw_requests'];
            $user->can_partners = $perms['can_partners'];
                // Permissions are embedded in the JWT, so a token issued under
                // the old perms must be invalidated to avoid staleness.
                $user->remember_token = null;
            }

            $user->updated_by = Auth::id();
            $user->save();

            DB::commit();

            return response()->json([
                'success' => true,
                'message' => 'Sub-admin updated successfully',
                'data'    => $this->present($user),
            ], 200);
        } catch (\Throwable $e) {
            DB::rollBack();
            Log::error('SubAdmin update failed', ['error' => $e->getMessage()]);
            return response()->json([
                'success' => false,
                'message' => 'Could not update sub-admin',
            ], 500);
        }
    }

    /** Toggle active flag. PATCH /sub-admins/status-update { id, is_active }. */
    public function statusUpdate(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'id'        => 'required|integer',
            'is_active' => 'required|boolean',
        ]);

        if ($validator->fails()) {
            return response()->json(['success' => false, 'errors' => $validator->errors()], 422);
        }

        $user = User::where('id', $request->id)
            ->where('role', User::ROLE_SUB_ADMIN)
            ->where('is_deleted', 0)
            ->first();

        if (!$user) {
            return response()->json(['success' => false, 'message' => 'Not found'], 404);
        }

        $user->is_active = (int) (bool) $request->is_active;
        $user->updated_by = Auth::id();
        // Disabling a sub-admin should drop their active session.
        if (!$user->is_active) {
            $user->remember_token = null;
        }
        $user->save();

        return response()->json([
            'success' => true,
            'message' => $user->is_active ? 'Sub-admin activated' : 'Sub-admin deactivated',
            'data'    => $this->present($user),
        ], 200);
    }

    /** Soft-delete a sub-admin (is_deleted = 1). */
    public function destroy(string $id)
    {
        $user = User::where('id', $id)
            ->where('role', User::ROLE_SUB_ADMIN)
            ->where('is_deleted', 0)
            ->first();

        if (!$user) {
            return response()->json(['success' => false, 'message' => 'Not found'], 404);
        }

        $user->is_deleted = 1;
        $user->is_active = 0;
        $user->remember_token = null;
        $user->updated_by = Auth::id();
        $user->save();

        return response()->json([
            'success' => true,
            'message' => 'Sub-admin deleted successfully',
        ], 200);
    }

    private function present(User $user): array
    {
        return [
            'id'                   => $user->id,
            'first_name'           => $user->first_name,
            'last_name'            => $user->last_name,
            'username'             => $user->username,
            'is_active'            => (int) $user->is_active,
            'role'                 => (int) $user->role,
            'can_daily_videos'     => (int) ($user->can_daily_videos ?? 0),
            'can_promotion_videos' => (int) ($user->can_promotion_videos ?? 0),
            'can_pin_requests'     => (int) ($user->can_pin_requests ?? 0),
            'can_suggestions'      => (int) ($user->can_suggestions ?? 0),
            'can_personal_documents' => (int) ($user->can_personal_documents ?? 0),
            'can_promotion_logs'   => (int) ($user->can_promotion_logs ?? 0),
            'can_plan_product'     => (int) ($user->can_plan_product ?? 0),
            'can_support_help'     => (int) ($user->can_support_help ?? 0),
            'can_promotion_settings' => (int) ($user->can_promotion_settings ?? 0),
            'can_withdraw_requests' => (int) ($user->can_withdraw_requests ?? 0),
            'can_partners'         => (int) ($user->can_partners ?? 0),
            'created_at'           => $user->created_at,
            'updated_at'           => $user->updated_at,
        ];
    }
}
