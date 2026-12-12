<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

Schedule::command('billing:rate-calls --chunk=200')
    ->everyMinute()
    ->withoutOverlapping()
    ->runInBackground();

// Closes CDRs the engine never finalised. Only calls older than the longest a call
// can last (ABSOLUTE_TIMEOUT 14400 s = 4 h, plus a margin): the engine finalises a
// CDR only while call_end is NULL, so closing a call that is still talking makes it
// free (RG, 4 Dec 2026: at 5 minutes, every call longer than that went unbilled).
Schedule::call(function () {
    \App\Models\CallRecord::where('status', 'in_progress')
        ->where('call_start', '<', now()->subMinutes(250))
        ->update([
            'status' => \Illuminate\Support\Facades\DB::raw("CASE WHEN disposition = 'ANSWERED' AND billsec > 0 THEN 'completed' ELSE 'unbillable' END"),
            'call_end' => \Illuminate\Support\Facades\DB::raw("COALESCE(call_end, call_start + INTERVAL GREATEST(duration, 1) SECOND)"),
        ]);
})->name('cleanup-stale-calls')->everyMinute()->withoutOverlapping();

Schedule::command('cdr:aggregate')
    ->everyFiveMinutes()
    ->withoutOverlapping()
    ->runInBackground();

// The 5-minute run only covers "today", so calls started after its last run
// before midnight, or still talking at midnight, never reached yesterday's
// summary (2 Dec: 357 calls short). Finalise yesterday once they have ended.
Schedule::command('cdr:aggregate', ['--date' => now()->subDay()->toDateString()])
    ->dailyAt('00:30')
    ->name('cdr-aggregate-yesterday')
    ->withoutOverlapping();

// Health check disabled — causes trunk auto-disable issues
// Trunk providers that don't respond to OPTIONS get flagged as 'down'
// which blocks call routing. Manual trunk management is more reliable.
// Schedule::command('trunk:health-check')->everyMinute()->withoutOverlapping()->runInBackground();

Schedule::command('billing:generate-invoices')
    ->monthlyOn(1, '02:00')
    ->withoutOverlapping();

Schedule::command('billing:check-low-balances')
    ->hourly()
    ->withoutOverlapping();

Schedule::command('billing:auto-recharge')
    ->everyFiveMinutes()
    ->withoutOverlapping();

Schedule::command('data:purge')
    ->dailyAt('03:00')
    ->withoutOverlapping();

// KYC API: drop stored first-responses (they hold encrypted passwords) after the 24 h replay window.
Schedule::command('model:prune', ['--model' => [\App\Models\KycApiIdempotency::class]])
    ->dailyAt('03:30')
    ->withoutOverlapping();
