<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

// Production has no always-on scheduler/worker on Fly (free allowance):
// the hourly GitHub Actions workflow POSTs /api/cron/maintenance, which
// runs due Shopify syncs and the daily push summary. This entry only
// matters if a scheduler is ever run locally.
Schedule::command('shopify:sync-scheduled')->hourlyAt(7);
