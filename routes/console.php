<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

Schedule::command('contextual-console:run-scheduled-sources')
    ->dailyAt('06:00');

// Website integrity monitoring is off unless WEBSITE_INTEGRITY_ENABLED is true; it runs after the
// plot ingest so price checks use that morning's plot snapshot, and finishes before the summary.
if (config('website_integrity.enabled')) {
    Schedule::command('contextual-console:website-integrity:inspect --scheduled')
        ->dailyAt((string) config('website_integrity.schedule_at', '06:10'))
        ->withoutOverlapping(120);
}

Schedule::command('contextual-console:daily-summary --email')
    ->dailyAt('06:30');

Schedule::command('contextual-console:backup-database')
    ->dailyAt('06:45');
