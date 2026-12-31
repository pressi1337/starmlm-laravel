<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

// Needs ONE server cron entry: * * * * * cd /path/to/app && php artisan schedule:run >> /dev/null 2>&1
// Payments whose result never reached us (app closed before returning, no
// callback): ask Omniware and record the real result, issuing the pin if paid.
// Each run logs one line to storage/logs/scheduler-YYYY-MM-DD.log.
Schedule::command('payments:recheck --source=schedule')->everyFiveMinutes()->withoutOverlapping();
