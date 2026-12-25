<?php

namespace App\Http\Controllers\V1\Api;

use App\Http\Controllers\Controller;
use App\Models\Partner;
use App\Traits\PartnerListing;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Validator;
use Tymon\JWTAuth\Facades\JWTAuth;

/**
 * Partner portal sign-in, sign-out, own profile (read-only) and password.
 *
 * Single session, the same way JwtAuthController does it for users: login
 * stores the new token's jti in partners.remember_token and
 * PartnerJwtMiddleware rejects any token whose jti differs, so signing in on
 * a second device ends the first session.
 */
class PartnerAuthController extends Controller
{
    use PartnerListing;

    /** POST partner/auth/login {username, password} */
    public function login(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'username' => 'required|string',
            'password' => 'required|string',
        ], [
            'username.required' => 'Invalid UserName',
            'password.required' => 'Invalid Password',
        ]);
        if ($validator->fails()) {
            return response()->json(['errors' => $validator->errors()], 422);
        }

        $partner = Partner::where('username', (string) $request->input('username'))
            ->where('is_deleted', 0)
            ->where('is_active', 1)
            ->first();

        // One message for both cases so the login cannot be used to find
        // which usernames exist.
        if (!$partner || !Hash::check((string) $request->input('password'), $partner->password)) {
            return response()->json([
                'success' => false,
                'message' => 'Invalid username or password',
                'code'    => 'invalid_credentials',
            ], 400);
        }

        try {
            $token = JWTAuth::fromUser($partner);
            $jti = JWTAuth::setToken($token)->getPayload()->get('jti');

            Partner::where('id', $partner->id)->update(['remember_token' => $jti]);

            return response()->json([
                'success' => true,
                'message' => 'logged in successfully',
                'data'    => ['access_token' => $token],
            ], 200);
        } catch (\Throwable $e) {
            Log::error('Partner login failed', ['partner_id' => $partner->id, 'error' => $e->getMessage()]);
            return response()->json([
                'success' => false,
                'message' => 'Internal Server Error',
                'code'    => 'internal_server_error',
            ], 500);
        }
    }

    /** POST partner/logout — clears the jti marker, so the token is dead. */
    public function logout(Request $request)
    {
        $partner = $request->attributes->get('partner');
        Partner::where('id', $partner->id)->update(['remember_token' => null]);
        try {
            JWTAuth::invalidate(JWTAuth::getToken());
        } catch (\Throwable $e) {
            Log::warning('Partner JWT invalidate failed on logout', ['error' => $e->getMessage()]);
        }

        return response()->json(['success' => true, 'message' => 'Logged out successfully'], 200);
    }

    /** GET partner/me — the partner's own record, read-only. */
    public function me(Request $request)
    {
        $partner = Partner::find($request->attributes->get('partner')->id);
        $data = self::presentPartner($partner);
        unset($data['link_code']);

        return response()->json(['success' => true, 'data' => $data], 200);
    }

    /** PATCH partner/changepassword {current_password, new_password} */
    public function changePassword(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'current_password' => 'required|string',
            'new_password'     => 'required|string|min:8|max:100|different:current_password',
        ]);
        if ($validator->fails()) {
            return response()->json(['errors' => $validator->errors()], 422);
        }

        $partner = Partner::find($request->attributes->get('partner')->id);
        if (!Hash::check((string) $request->input('current_password'), $partner->password)) {
            return response()->json(['message' => 'Current password is incorrect', 'status' => 400], 400);
        }

        Partner::where('id', $partner->id)->update(['password' => Hash::make((string) $request->input('new_password'))]);

        return response()->json(['message' => 'Password successfully changed.', 'status' => 200], 200);
    }
}
