<?php

namespace App\Http\Middleware;

use App\Models\UserPromoter;
use App\Services\PaymentSettlement;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

class PromoterMaintenanceSweep
{
    /**
     * Throttle window in seconds — the sweep runs at most once per this many
     * seconds, regardless of how many requests arrive.
     */
    private const EVERY_SECONDS = 60;

    public function handle(Request $request, Closure $next)
    {
        return $next($request);
    }

    /**
     * Cron-less, traffic-driven maintenance. After the response is sent, at
     * most once per minute (throttled via the cache), apply the time-based
     * promoter transitions:
     *   - raise Terms & Conditions for requests pending > 10 minutes.
     * (Pending requests are never auto-rejected: they stay open until paid
     * and pinned, or an admin rejects them.)
     *
     * Because it rides on ordinary request traffic, it needs no scheduler cron
     * and no queue worker — as long as the app is being used it behaves like an
     * every-minute job. The throttle keeps it to one sweep per minute no matter
     * the request volume, and the underlying sweep methods are idempotent so a
     * rare double-run is harmless. It runs in terminate() so it never adds
     * latency to the user's response.
     */
    public function terminate(Request $request, $response): void
    {
        try {
            // Cheap read first so the vast majority of requests do no write.
            if (Cache::get('promoter_maint_sweep_at') !== null) {
                return;
            }
            // Atomic claim: only the first request in this window proceeds.
            if (!Cache::add('promoter_maint_sweep_at', 1, self::EVERY_SECONDS)) {
                return;
            }

            UserPromoter::autoRaiseDueTerms(0);
        } catch (\Throwable $e) {
            Log::error('Promoter maintenance sweep failed', ['error' => $e->getMessage()]);
        }

        // Backup for the scheduled payments:recheck when the server cron is
        // not set up: at most every 5 minutes, a few pending payments.
        try {
            if (Cache::add('payment_recheck_sweep_at', 1, 300)) {
                app(PaymentSettlement::class)->recheckPending(5, 48, 2, 'sweep');
            }
        } catch (\Throwable $e) {
            Log::error('Payment re-check sweep failed', ['error' => $e->getMessage()]);
        }
    }
}
