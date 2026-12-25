<?php

namespace App\Http\Middleware;

use App\Models\Partner;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Tymon\JWTAuth\Exceptions\JWTException;
use Tymon\JWTAuth\Exceptions\TokenExpiredException;
use Tymon\JWTAuth\Exceptions\TokenInvalidException;
use Tymon\JWTAuth\Facades\JWTAuth;

/**
 * Partner portal guard (alias `partnerjwt`).
 *
 * Mirrors JwtMiddleware / UserJwtMiddleware, with one extra check those two
 * do not need: the token must have been minted for a Partner. jwt.lock_subject
 * puts prv = sha1(model class) in every token, so a User token (prv =
 * sha1(App\Models\User)) is refused here even when its `sub` happens to equal
 * a partner id.
 *
 * Single session: the token's jti must equal partners.remember_token, which
 * PartnerAuthController::login sets and logout / deactivation / a password
 * reset by the admin clear. A newer login elsewhere therefore kicks this one.
 */
class PartnerJwtMiddleware
{
    public function handle(Request $request, Closure $next)
    {
        try {
            $payload = JWTAuth::parseToken()->getPayload();

            if ($payload->get('prv') !== sha1(Partner::class)) {
                return $this->unauthorized();
            }

            $partner = Partner::where('id', $payload->get('sub'))
                ->where('is_deleted', 0)
                ->where('is_active', 1)
                ->first();
            if (!$partner) {
                return $this->unauthorized();
            }

            if (!is_string($partner->remember_token) || $payload->get('jti') !== $partner->remember_token) {
                return response()->json([
                    'success' => false,
                    'message' => 'Session expired. Please login again.',
                    'code' => 'session_expired',
                    'error' => [
                        'session' => 'New login detected on another system.',
                    ],
                ], 401);
            }

            Auth::guard('partnerjwt')->setUser($partner);
            $request->attributes->set('partner', $partner);
        } catch (TokenExpiredException $e) {
            return response()->json([
                'success' => false,
                'message' => 'Token has expired',
                'code' => 'token_expired',
                'error' => ['token' => 'Token has expired'],
            ], 401);
        } catch (TokenInvalidException $e) {
            return response()->json([
                'success' => false,
                'message' => 'Invalid token',
                'code' => 'invalid_token',
                'error' => ['token' => 'Invalid token'],
            ], 401);
        } catch (JWTException $e) {
            return response()->json([
                'success' => false,
                'message' => 'Token not provided or malformed',
                'code' => 'token_missing',
                'error' => ['token' => 'Token not provided or malformed'],
            ], 401);
        }

        return $next($request);
    }

    private function unauthorized()
    {
        return response()->json([
            'success' => false,
            'message' => 'Unauthorized',
            'code' => 'unauthorized',
            'error' => ['general' => 'Unauthorized'],
        ], 401);
    }
}
