<?php

namespace App\Http\Controllers\V1\Api;

use App\Http\Controllers\Controller;
use App\Traits\HandlesJson;
use App\Models\TrainingVideo;
use Illuminate\Http\Request;


use App\Models\User;
use App\Models\UserTrainingVideo;
use Illuminate\Support\Facades\Validator;
use App\Rules\MobileNumber;
use App\Rules\UniqueActive;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use App\Models\UserBankDetail;
use App\Exports\UserManagementExport;
use Maatwebsite\Excel\Facades\Excel;

class ReferralController extends Controller
{
    use HandlesJson;
    /**
     * Display a listing of the resource.
     *
     * @return \Illuminate\Http\Response
     */
    protected $messages;
    protected array $sortable = ['created_at', 'username', 'first_name', 'last_name', 'mobile', 'id'];
    protected array $filterable = ['username', 'first_name', 'last_name', 'mobile', 'is_active', 'id', 'fromdate', 'todate', 'current_promoter_level'];
    public function __construct()
    {
        $this->messages = [
            "first_name.required" => "First Name Required",
            "last_name.required" => "Last Name Required",
            "dob.required" => "DOB Required",
            "mobile.required" => "Mobile Required",
            "nationality.required" => "Nationality Required",
            "state.required" => "State Required",
            "city.required" => "City Required",
            "district.required" => "District Required",
            "pin_code.required" => "Pin Code Required",
            "language.required" => "Language Required",
            "username.required" => "Username Required",
            "password.required" => "Password Required",
            "mobile.unique" => "Mobile Already Exists",
            "username.unique" => "Username Already Exists",
            "password.confirmed" => "Password Confirmation Mismatch",
            "password.min" => "Password Must Be At Least 6 Characters Long",
            // Length/character rules live in App\Rules\MobileNumber, which
            // carries its own message — no mobile.max / mobile.string here.
            "mobile.required" => "Mobile Required",
            "nationality.max" => "Nationality Must Be At Most 100 Characters Long",
            "nationality.string" => "Nationality Must Be A String",
            "state.max" => "State Must Be At Most 100 Characters Long",
            "state.string" => "State Must Be A String",
            "city.max" => "City Must Be At Most 100 Characters Long",
            "city.string" => "City Must Be A String",
            "district.max" => "District Must Be At Most 100 Characters Long",
            "district.string" => "District Must Be A String",
            "pin_code.max" => "Pin Code Must Be At Most 20 Characters Long",
            "pin_code.string" => "Pin Code Must Be A String",
            "language.max" => "Language Must Be At Most 50 Characters Long",
            "language.string" => "Language Must Be A String",
            "username.max" => "Username Must Be At Most 100 Characters Long",
            "username.string" => "Username Must Be A String",
            "password.max" => "Password Must Be At Most 100 Characters Long",
            "password.string" => "Password Must Be A String",

        ];
    }
    public function index(Request $request)
    {
        try {
            if (!Auth::check()) {
                return response()->json(['success' => false, 'message' => 'Unauthorized'], 401);
            }

            // Default sorting
            $sort_column = $request->query('sort_column', 'created_at');
            $sort_direction = strtoupper($request->query('sort_direction', 'DESC')) === 'ASC' ? 'ASC' : 'DESC';
            if (!in_array($sort_column, $this->sortable, true)) {
                $sort_column = 'created_at';
            }

            // Pagination parameters
            $page_size = max(0, (int) $request->query('page_size', 10)); // 0 disables pagination
            $page_number = max(1, (int) $request->query('page_number', 1));
            $search_term = trim((string) $request->query('search', ''));

            // Parse search_param JSON safely
            $search_param = $this->safeJsonDecode($request->query('search_param', '{}'));
            // Start building the query
            $query = User::query();

            // Apply default filters
            $query->where('is_deleted', 0)->where('referred_by', Auth::id());

            // Apply search_param filters (whitelisted)
            foreach (($search_param ?? []) as $key => $value) {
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
                        } elseif ($key === 'current_promoter_level' && $value === 'null') {
                            // 'null' sentinel from the Trainee filter option.
                            $query->whereNull('current_promoter_level');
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
                // Whole days: the To date itself is included.
                $query->whereDate('created_at', '>=', $fromDate)->whereDate('created_at', '<=', $toDate);
            } elseif ($fromDate) {
                $query->whereDate('created_at', '>=', $fromDate);
            } elseif ($toDate) {
                $query->whereDate('created_at', '<=', $toDate);
            }

            // Apply search filter across common fields + referrer username.
            if ($search_term !== '') {
                $query->where(function ($q) use ($search_term) {
                    $like = '%' . $search_term . '%';
                    $q->where('username', 'LIKE', $like)
                        ->orWhere('first_name', 'LIKE', $like)
                        ->orWhere('last_name', 'LIKE', $like)
                        ->orWhere('mobile', 'LIKE', $like)
                        ->orWhereHas('referrer', function ($r) use ($like) {
                            $r->where('username', 'LIKE', $like);
                        });
                });
            }

            // Get total records for pagination
            $total_records = $query->count();

            // Apply sorting and pagination
            $users = $query->orderBy($sort_column, $sort_direction)
                ->when($page_size > 0, function ($q) use ($page_size, $page_number) {
                    return $q->skip(($page_number - 1) * $page_size)
                        ->take($page_size);
                })
                ->get()
                ->map(function ($user) {
                    $user->created_at_formatted = $user->created_at
                        ? $user->created_at->format('d-m-Y h:i A')
                        : '-';
                    $user->updated_at_formatted = $user->updated_at
                        ? $user->updated_at->format('d-m-Y h:i A')
                        : '-';
                    return $user;
                });

            // Build the response
            return response()->json([
                'success' => true,
                'message' => 'Success',
                'data' => $users,
                'pageInfo' => [
                    'page_size' => $page_size,
                    'page_number' => $page_number,
                    'total_pages' => $page_size > 0 ? (int) ceil($total_records / max(1, $page_size)) : 1,
                    'total_records' => $total_records
                ]
            ], 200);
        } catch (\Throwable $e) {
            Log::error('Referral index failed', ['error' => $e->getMessage()]);
            return response()->json(['success' => false, 'message' => 'Something went wrong'], 500);
        }
    }

    public function allReferral(Request $request)
    {
        try {
            if (!Auth::check()) {
                return response()->json(['success' => false, 'message' => 'Unauthorized'], 401);
            }

            // Default sorting
            $sort_column = $request->query('sort_column', 'created_at');
            $sort_direction = strtoupper($request->query('sort_direction', 'DESC')) === 'ASC' ? 'ASC' : 'DESC';
            if (!in_array($sort_column, $this->sortable, true)) {
                $sort_column = 'created_at';
            }

            // Pagination parameters
            $page_size = max(0, (int) $request->query('page_size', 10)); // 0 disables pagination
            $page_number = max(1, (int) $request->query('page_number', 1));
            $search_term = trim((string) $request->query('search', ''));

            // Parse search_param JSON safely
            $search_param = $this->safeJsonDecode($request->query('search_param', '{}'));    
            // Start building the query
            $query = User::query();

            // Apply default filters
            $query->where('is_deleted', 0)->where('role',2);

            // Apply search_param filters (whitelisted)
            foreach (($search_param ?? []) as $key => $value) {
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
                        } elseif ($key === 'current_promoter_level' && $value === 'null') {
                            // 'null' sentinel from the Trainee filter option.
                            $query->whereNull('current_promoter_level');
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
                // Whole days: the To date itself is included.
                $query->whereDate('created_at', '>=', $fromDate)->whereDate('created_at', '<=', $toDate);
            } elseif ($fromDate) {
                $query->whereDate('created_at', '>=', $fromDate);
            } elseif ($toDate) {
                $query->whereDate('created_at', '<=', $toDate);
            }

            // Apply search filter across common fields + referrer username.
            if ($search_term !== '') {
                $query->where(function ($q) use ($search_term) {
                    $like = '%' . $search_term . '%';
                    $q->where('username', 'LIKE', $like)
                        ->orWhere('first_name', 'LIKE', $like)
                        ->orWhere('last_name', 'LIKE', $like)
                        ->orWhere('mobile', 'LIKE', $like)
                        ->orWhereHas('referrer', function ($r) use ($like) {
                            $r->where('username', 'LIKE', $like);
                        });
                });
            }

            // Get total records for pagination
            $total_records = $query->count();

            // Aggregate cards — same scope as the list (date range + search +
            // promoter level) but ignore the active-status dropdown so the
            // Active tile stays meaningful. Built fresh to avoid breaking the
            // builder's where/bindings sync.
            $levelFilter = $search_param['current_promoter_level'] ?? null;
            $statsBase = function () use ($fromDate, $toDate, $search_term, $levelFilter) {
                $q = User::query()->where('is_deleted', 0)->where('role', 2);
                if (is_array($levelFilter)) {
                    if (!empty($levelFilter)) {
                        $q->whereIn('current_promoter_level', $levelFilter);
                    }
                } elseif ($levelFilter === 'null') {
                    $q->whereNull('current_promoter_level');   // Trainee
                } elseif ($levelFilter !== null && $levelFilter !== '') {
                    $q->where('current_promoter_level', $levelFilter);
                }
                if ($fromDate && $toDate) {
                    // Whole days: the To date itself is included.
                    $q->whereDate('created_at', '>=', $fromDate)->whereDate('created_at', '<=', $toDate);
                } elseif ($fromDate) {
                    $q->whereDate('created_at', '>=', $fromDate);
                } elseif ($toDate) {
                    $q->whereDate('created_at', '<=', $toDate);
                }
                if ($search_term !== '') {
                    $q->where(function ($qq) use ($search_term) {
                        $like = '%' . $search_term . '%';
                        $qq->where('username', 'LIKE', $like)
                            ->orWhere('first_name', 'LIKE', $like)
                            ->orWhere('last_name', 'LIKE', $like)
                            ->orWhere('mobile', 'LIKE', $like)
                            ->orWhereHas('referrer', function ($r) use ($like) {
                                $r->where('username', 'LIKE', $like);
                            });
                    });
                }
                return $q;
            };

            $stats = [
                'total_users'          => $statsBase()->count(),
                'total_active_users'   => $statsBase()->where('is_active', 1)->count(),
                'new_users_today'      => $statsBase()->whereDate('created_at', today())->count(),
                'new_users_this_month' => $statsBase()
                    ->whereMonth('created_at', now()->month)
                    ->whereYear('created_at', now()->year)
                    ->count(),
            ];

            // Apply sorting and pagination
            $users = $query->orderBy($sort_column, $sort_direction)
                ->when($page_size > 0, function ($q) use ($page_size, $page_number) {
                    return $q->skip(($page_number - 1) * $page_size)
                        ->take($page_size);
                })
                ->with('referrer')
                ->with('bankDetail')
                ->get()
                ->map(function ($user) {
                    $user->created_at_formatted = $user->created_at
                        ? $user->created_at->format('d-m-Y h:i A')
                        : '-';
                    $user->updated_at_formatted = $user->updated_at
                        ? $user->updated_at->format('d-m-Y h:i A')
                        : '-';
                    // Attach ceiling info so the admin column can show
                    // "current potential / max for level" at both per-video
                    // and per-day granularity without a second round-trip.
                    // Daily multiplier is level-aware: L0/L1/L2 watch only
                    // 2 videos/day, L3/L4 watch 4 videos/day.
                    $level = $user->current_promoter_level;
                    $info = User::getLevelEarningInfo($level);
                    $perVideoCurrent = $level === null
                        ? 0.0
                        : $user->computeCurrentPerVideoPotential();
                    $videosPerDay = User::videosPerDay($level);
                    $user->ceiling_info = [
                        'level'              => $level,
                        'videos_per_day'     => $videosPerDay,
                        'per_video_current'  => round($perVideoCurrent, 2),
                        'per_video_max'      => (float) $info['max'],
                        'daily_current'      => round($perVideoCurrent * $videosPerDay, 2),
                        'daily_max'          => round($info['max'] * $videosPerDay, 2),
                        'is_fully_eligible'  => $level !== null && $perVideoCurrent + 0.01 >= (float) $info['max'],
                    ];
                    return $user;
                });

            // Build the response
            return response()->json([
                'success' => true,
                'message' => 'Success',
                'data' => $users,
                'stats' => $stats,
                'pageInfo' => [
                    'page_size' => $page_size,
                    'page_number' => $page_number,
                    'total_pages' => $page_size > 0 ? (int) ceil($total_records / max(1, $page_size)) : 1,
                    'total_records' => $total_records
                ]
            ], 200);
        } catch (\Throwable $e) {
            Log::error('Referral index failed', ['error' => $e->getMessage()]);
            return response()->json(['success' => false, 'message' => 'Something went wrong'], 500);
        }
    }

    /**
     * Excel export for the admin User Management page. Reuses the same
     * filter pipeline as allReferral() so the download mirrors whatever the
     * admin currently sees on screen (search, current_promoter_level,
     * fromdate/todate). Pagination is skipped — the entire filtered set is
     * exported.
     */
    public function exportExcel(Request $request)
    {
        try {
            if (!Auth::check()) {
                return response()->json(['success' => false, 'message' => 'Unauthorized'], 401);
            }

            $search_term = trim((string) $request->query('search', ''));
            $search_param = $this->safeJsonDecode($request->query('search_param', '{}'));

            $query = User::query()
                ->where('is_deleted', 0)
                ->where('role', 2);

            foreach (($search_param ?? []) as $key => $value) {
                if ($value === '' || $value === null) {
                    continue;
                }
                if (in_array($key, $this->filterable, true)) {
                    if (is_array($value)) {
                        if (!empty($value)) {
                            $query->whereIn($key, $value);
                        }
                    } else {
                        if ($key === 'fromdate' || $key === 'todate') {
                            continue;
                        }
                        if ($key === 'current_promoter_level' && $value === 'null') {
                            $query->whereNull('current_promoter_level');
                            continue;
                        }
                        $query->where($key, $value);
                    }
                }
            }

            $fromDate = $search_param['fromdate'] ?? null;
            $toDate = $search_param['todate'] ?? null;
            if ($fromDate && $toDate) {
                // Whole days: the To date itself is included.
                $query->whereDate('created_at', '>=', $fromDate)->whereDate('created_at', '<=', $toDate);
            } elseif ($fromDate) {
                $query->whereDate('created_at', '>=', $fromDate);
            } elseif ($toDate) {
                $query->whereDate('created_at', '<=', $toDate);
            }

            if ($search_term !== '') {
                $query->where(function ($q) use ($search_term) {
                    $like = '%' . $search_term . '%';
                    $q->where('username', 'LIKE', $like)
                        ->orWhere('first_name', 'LIKE', $like)
                        ->orWhere('last_name', 'LIKE', $like)
                        ->orWhere('mobile', 'LIKE', $like)
                        ->orWhereHas('referrer', function ($r) use ($like) {
                            $r->where('username', 'LIKE', $like);
                        });
                });
            }

            $users = $query->orderBy('created_at', 'DESC')
                ->with('referrer')
                ->get();

            return Excel::download(
                new UserManagementExport($users),
                'users_' . date('Y-m-d_H-i-s') . '.xlsx'
            );
        } catch (\Throwable $e) {
            Log::error('User Management export failed', ['error' => $e->getMessage()]);
            return response()->json(['success' => false, 'message' => 'Failed to export data'], 500);
        }
    }


    /**
     * Show the form for creating a new resource.
     *
     * @return \Illuminate\Http\Response
     */
    public function create()
    {
        // API context: return a sample payload template for Postman
        return response()->json([
            'success' => true,
            'message' => 'Sample payload template',
            'data' => [
                'first_name' => 'John',
                'last_name' => 'Doe',
                'dob' => '1990-01-01',
                'mobile' => '+911234567890',
                'nationality' => 'Indian',
                'state' => 'State name',
                'city' => 'City name',
                'district' => 'District name',
                'pin_code' => '560001',
                'language' => 'English',
                'username' => 'john_doe_90',
                'password' => 'Secret123',
                'password_confirmation' => 'Secret123',
                'is_active' => true
            ]
        ], 200);
    }

    /**
     * Store a newly created resource in storage.
     *
     * @param  \Illuminate\Http\Request  $request
     * @return \Illuminate\Http\Response
     */
    public function store(Request $request)
    {
        try {
            if ($request->has('mobile')) {
                $request->merge(['mobile' => MobileNumber::normalize($request->input('mobile'))]);
            }

            // Validation
            $validator = Validator::make($request->all(), [
                'first_name'    => 'required|string|max:100',
                'last_name'     => 'required|string|max:100',
                'dob'           => [
                    'nullable',
                    'date',
                    function ($attribute, $value, $fail) {
                        if ($value) {
                            $age = \Carbon\Carbon::parse($value)->age;
                            if ($age < 18) {
                                $fail('The ' . $attribute . ' must indicate that the user is at least 18 years old.');
                            }
                        }
                    },
                ],
                'mobile'        => ['required', new MobileNumber(), new UniqueActive('users', 'mobile', null, [])],
                'nationality'   => 'nullable|string|max:100',
                'state'         => 'nullable|string|max:100',
                'city'          => 'nullable|string|max:100',
                'district'      => 'nullable|string|max:100',
                'pin_code'      => 'nullable|string|max:20',
                'language'      => 'nullable|string|max:50',
                'username'      => 'required|string|max:100|unique:users,username',
                'password'      => 'required|min:6|confirmed',
], $this->messages);
            if ($validator->fails()) {
                return response()->json(['errors' => $validator->errors()], 422);
            }

            DB::beginTransaction();

            $auth_user_id = Auth::id();
            $w = new User();
            $w->first_name = $request->first_name;
            $w->last_name = $request->last_name;
            $w->username = $request->username;
            $w->dob = $request->dob;
            $w->mobile = $request->mobile;
            $w->nationality = $request->nationality;
            $w->state = $request->state;
            $w->city = $request->city;
            $w->district = $request->district;
            $w->pin_code = $request->pin_code;
            $w->language = $request->language;
            $w->password = Hash::make($request->password);
            $w->pwd_text = $request->password;
            $w->referred_by = $auth_user_id;
            $w->referral_code = User::generateReferralCode();
            // Same auto-issued customer_id as the public register flow.
            $w->customer_id = User::nextCustomerId();
            // Use provided is_active/active when present; default to 1 when absent
            $isActiveInput = $request->has('is_active') ? $request->input('is_active') : ($request->has('active') ? $request->input('active') : 1);
            $w->is_active = (int) $isActiveInput ? 1 : 0;
            $w->created_by =  $auth_user_id;
            $w->updated_by =  $auth_user_id;
            $w->save();
            // assign Day 1
            $day1Video = TrainingVideo::where('day', 1)
                ->where('is_active', 1)
                ->where('is_deleted', 0)
                ->first();
            if($request->hasAny(['acc_no', 'acc_name', 'ifsc_code', 'bank_name', 'branch_name', 'address'])){
                $data = [
                    'user_id' => $w->id,
                    'acc_no' => $request->acc_no,
                    'acc_name' => $request->acc_name,
                    'ifsc_code' => $request->ifsc_code,
                    'bank_name' => $request->bank_name,
                    'branch_name' => $request->branch_name,
                    'address' => $request->address,
                ];

                $record = UserBankDetail::updateOrCreate(['user_id' => $w->id], $data);
            }
            if ($day1Video) {
                $user_training = new UserTrainingVideo();
                $user_training->user_id = $w->id;
                $user_training->training_video_id = $day1Video->id;
                $user_training->day = 1;
                $user_training->status = UserTrainingVideo::STATUS_ASSIGNED;
                $user_training->assigned_at = now();
                $user_training->created_by = $auth_user_id;
                $user_training->updated_by = $auth_user_id;
                $user_training->save();
            }

            DB::commit();

            return response()->json(['message' => 'Created successfully', 'status' => 200]);
        } catch (\Throwable $e) {
            DB::rollBack();
            Log::error('Referral store failed', ['error' => $e->getMessage(), 'trace' => $e->getTraceAsString()]);
            return response()->json(['message' => 'Something went wrong', 'status' => 500], 500);
        }
    }

    /**
     * Display the specified resource.
     *
     * @param  int  $id
     * @return \Illuminate\Http\Response
     */
    public function show($id)
    {
        try {
            if (!Auth::check()) {
                return response()->json(['success' => false, 'message' => 'Unauthorized'], 401);
            }
            $referral = User::where('users.id', $id)
                ->where('users.is_deleted', 0)
                ->leftJoin('user_bank_details', 'user_bank_details.user_id', '=', 'users.id')
                ->select('users.*', 'user_bank_details.*')
                ->first();

            if (!$referral) {
                return response()->json(['success' => false, 'message' => 'Not found'], 400);
            }

            return response()->json([
                'success' => true,
                'message' => 'Success',
                'data' => $referral
            ], 200);
        } catch (\Throwable $e) {
            Log::error('Referral show failed', ['error' => $e->getMessage()]);
            return response()->json(['success' => false, 'message' => $e], 500);
        }
    }

    /**
     * Show the form for editing the specified resource.
     *
     * @param  int  $id
     * @return \Illuminate\Http\Response
     */
    public function edit($id)
    {
        try {
            if (!Auth::check()) {
                return response()->json(['success' => false, 'message' => 'Unauthorized'], 401);
            }

            $referral = User::where('id', $id)
                ->where('is_deleted', 0)
                ->first();

            if (!$referral) {
                return response()->json(['success' => false, 'message' => 'Not found'], 400);
            }

            return response()->json([
                'success' => true,
                'message' => 'Success',
                'data' => $referral,
            ], 200);
        } catch (\Throwable $e) {
            Log::error('Referral edit failed', ['error' => $e->getMessage()]);
            return response()->json(['success' => false, 'message' => 'Something went wrong'], 500);
        }
    }

    /**
     * Update the specified resource in storage.
     *
     * @param  \Illuminate\Http\Request  $request
     * @param  int  $id
     * @return \Illuminate\Http\Response
     */
    public function update(Request $request, $id)
    {
        try {
            if (!Auth::check()) {
                return response()->json(['success' => false, 'message' => 'Unauthorized'], 401);
            }

            // Find the referral user
            $referral = User::where('id', $id)
                ->where('is_deleted', 0)
                // ->where('referred_by', Auth::id())
                ->first();

            if (!$referral) {
                return response()->json(['success' => false, 'message' => 'Not found'], 400);
            }

            if ($request->has('mobile')) {
                $request->merge(['mobile' => MobileNumber::normalize($request->input('mobile'))]);
            }

            // Validation rules - similar to store but adjusted for update
            $validator = Validator::make($request->all(), [
                'first_name'    => 'required|string|max:100',
                'last_name'     => 'required|string|max:100',
                'dob'           => [
                    'nullable',
                    'date',
                    function ($attribute, $value, $fail) {
                        if ($value) {
                            $age = \Carbon\Carbon::parse($value)->age;
                            if ($age < 18) {
                                $fail('The ' . $attribute . ' must indicate that the user is at least 18 years old.');
                            }
                        }
                    },
                ],
                'mobile'        => ['required', new MobileNumber(), new UniqueActive('users', 'mobile', $id, [])],
                'nationality'   => 'nullable|string|max:100',
                'state'         => 'nullable|string|max:100',
                'city'          => 'nullable|string|max:100',
                'district'      => 'nullable|string|max:100',
                'pin_code'      => 'nullable|string|max:20',
                'language'      => 'nullable|string|max:50',
                'is_active'     => 'nullable|boolean',
            ], $this->messages);

            if ($validator->fails()) {
                return response()->json(['errors' => $validator->errors()], 422);
            }

            DB::beginTransaction();

            $auth_user_id = Auth::id();

            // Update user fields
            $referral->first_name = $request->first_name;
            $referral->last_name = $request->last_name;
            $referral->dob = $request->dob;
            $referral->mobile = $request->mobile;
            $referral->nationality = $request->nationality;
            $referral->state = $request->state;
            $referral->city = $request->city;
            $referral->district = $request->district;
            $referral->pin_code = $request->pin_code;
            $referral->language = $request->language;
            $referral->updated_by = $auth_user_id;


            // Handle is_active field
            if ($request->has('is_active')) {
                $referral->is_active = (int) $request->is_active ? 1 : 0;
            }
            if($request->hasAny(['acc_no', 'acc_name', 'ifsc_code', 'bank_name', 'branch_name', 'address'])){
                $data = [
                    'user_id' => $id,
                    'acc_no' => $request->acc_no,
                    'acc_name' => $request->acc_name,
                    'ifsc_code' => $request->ifsc_code,
                    'bank_name' => $request->bank_name,
                    'branch_name' => $request->branch_name,
                    'address' => $request->address,
                ];

                $record = UserBankDetail::updateOrCreate(['user_id' => $id], $data);
            }

            $referral->save();

            DB::commit();

            return response()->json([
                'success' => true,
                'message' => 'Updated successfully'
            ], 200);

        } catch (\Throwable $e) {
            DB::rollBack();
            Log::error('Referral update failed', [
                'error' => $e->getMessage(),
                'user_id' => $id
            ]);
            return response()->json([
                'success' => false,
                'message' => 'Something went wrong'
            ], 500);
        }
    }

    /**
     * Remove the specified resource from storage.
     *
     * @param  int  $id
     * @return \Illuminate\Http\Response
     */
    public function destroy($id) {}

    /**
     * Multi-level referral tree rooted at the given user. Recurses down
     * (children → grandchildren → …) up to a depth limit so the response
     * stays bounded even on pathological networks. Each node exposes the
     * minimum fields the admin tree UI needs to render a name + level chip.
     */
    public function referralTree(Request $request, $userId)
    {
        try {
            if (!Auth::check()) {
                return response()->json(['success' => false, 'message' => 'Unauthorized'], 401);
            }
            $root = User::where('id', $userId)->where('is_deleted', 0)->first();
            if (!$root) {
                return response()->json(['success' => false, 'message' => 'User not found'], 404);
            }
            $maxDepth = 10;
            return response()->json([
                'success' => true,
                'data'    => $this->buildReferralNode($root, $maxDepth),
            ], 200);
        } catch (\Throwable $e) {
            Log::error('Referral tree failed', ['error' => $e->getMessage(), 'user_id' => $userId]);
            return response()->json(['success' => false, 'message' => 'Something went wrong'], 500);
        }
    }

    /**
     * Recursively walk the referrals hasMany. `depth_left == 0` stops the
     * descent but still emits the node itself so the UI can show a
     * "truncated" indicator if it ever matters.
     */
    private function buildReferralNode(User $user, int $depthLeft): array
    {
        $node = [
            'id'                     => $user->id,
            'username'               => $user->username,
            'customer_id'            => $user->customer_id,
            'first_name'             => $user->first_name,
            'last_name'              => $user->last_name,
            'current_promoter_level' => $user->current_promoter_level,
            'is_distributor'         => (int) ($user->is_distributor ?? 0),
            'is_active'              => (int) ($user->is_active ?? 0),
            'children'               => [],
        ];
        if ($depthLeft <= 0) {
            return $node;
        }
        $children = User::where('referred_by', $user->id)
            ->where('is_deleted', 0)
            ->orderBy('created_at', 'asc')
            ->get();
        foreach ($children as $child) {
            $node['children'][] = $this->buildReferralNode($child, $depthLeft - 1);
        }
        return $node;
    }
}
