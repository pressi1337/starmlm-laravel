<?php

namespace App\Console\Commands;

use App\Services\PaymentSettlement;
use Illuminate\Console\Command;

/**
 * Re-check promoter plan payments still "pending" with Omniware's Payment
 * Status API and record the real result (a success issues the pin).
 *
 * Catches payments whose result never reached us — the payer closed the app
 * before returning, and no server callback arrived. Scheduled every 5 minutes
 * (routes/console.php); needs the server cron for `schedule:run`, and this
 * server's IP whitelisted with Omniware for the Status API.
 */
class RecheckPendingPayments extends Command
{
    protected $signature = 'payments:recheck
        {--limit=50 : Most payments to check in one run}
        {--hours=48 : Only payments started within this many hours}
        {--source=manual : Who runs it, for the scheduler log}';

    protected $description = 'Re-check pending Omniware plan payments and record their real result';

    public function handle(PaymentSettlement $settlement): int
    {
        $r = $settlement->recheckPending((int) $this->option('limit'), (int) $this->option('hours'), 2, (string) $this->option('source'));

        if ($r['skipped']) {
            $this->info('Skipped: gateway not configured, or paused after a lookup error (30 min).');
            return self::SUCCESS;
        }

        $this->info("Checked {$r['checked']}, settled {$r['settled']}.");
        if ($r['error'] !== null) {
            $this->warn('Stopped on a lookup error (paused 30 min): ' . $r['error']);
        }
        return self::SUCCESS;
    }
}
