<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;

/**
 * HMAC check for calls from the Starpoint link hub (alias `link.signature`),
 * contract §2:
 *
 *   X-Link-Key        key id; only `hub` is accepted here
 *   X-Link-Timestamp  unix seconds; |now - ts| must be <= the window (300 s)
 *   X-Link-Signature  lowercase hex HMAC-SHA256(secret,
 *                     "{ts}.{METHOD}.{path_with_query}.{raw_body}")
 *
 * path_with_query is the request URI exactly as sent (path + query string).
 * The secret is LINK_HUB_SECRET from .env; with no secret configured every
 * call is refused (fail closed). Comparison is hash_equals.
 *
 * Any failure: 401 {success:false, code:"bad_signature"}.
 */
class VerifyLinkSignature
{
    public function handle(Request $request, Closure $next)
    {
        $keys = (array) config('services.link.keys', []);
        $window = (int) config('services.link.window', 300);

        $keyId = (string) $request->header('X-Link-Key', '');
        $timestamp = (string) $request->header('X-Link-Timestamp', '');
        $signature = (string) $request->header('X-Link-Signature', '');

        $secret = $keys[$keyId] ?? null;
        if (!is_string($secret) || strlen($secret) < 32) {
            if ($keyId !== '' && isset($keys[$keyId])) {
                Log::error('Link signature: secret for key id is missing or shorter than 32 bytes', ['key_id' => $keyId]);
            }
            return $this->fail('Unknown key');
        }

        if (preg_match('/^\d{1,12}$/', $timestamp) !== 1 || abs(time() - (int) $timestamp) > $window) {
            return $this->fail('Timestamp outside the allowed window');
        }

        if (preg_match('/^[0-9a-f]{64}$/', $signature) !== 1) {
            return $this->fail('Malformed signature');
        }

        $message = $timestamp . '.' . strtoupper($request->getMethod()) . '.' . $request->getRequestUri() . '.' . $request->getContent();
        $expected = hash_hmac('sha256', $message, $secret);

        if (!hash_equals($expected, $signature)) {
            return $this->fail('Signature mismatch');
        }

        $request->attributes->set('link_key_id', $keyId);

        return $next($request);
    }

    private function fail(string $reason)
    {
        return response()->json([
            'success' => false,
            'code'    => 'bad_signature',
            'message' => $reason,
        ], 401);
    }
}
