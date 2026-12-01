<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

// Runs on the worker environment (Dockerfile.worker).

// Ledger integrity
Schedule::command('transactions:verify-integrity')->hourly();
Schedule::command('transactions:verify-chains')->daily();

// Savings
Schedule::command('savings:process-contributions')->hourly();
Schedule::command('savings:accrue-flexi-interest')->dailyAt('00:30');
Schedule::command('savings:process-matured-fixed-plans')->dailyAt('01:15');

// AML
Schedule::command('aml:monitor')->everyFifteenMinutes()->withoutOverlapping();
Schedule::command('aml:score-customers')->hourly()->withoutOverlapping();

// Money waiting for VFD or a provider
Schedule::command('vfd:settle-pending')->everyFiveMinutes()->withoutOverlapping();
Schedule::command('vfd:process-inward-credits')->everyFiveMinutes()->withoutOverlapping();
Schedule::command('transfers:sweep-fees')->everyFiveMinutes()->withoutOverlapping();
Schedule::command('fx:settle-conversions')->everyFiveMinutes()->withoutOverlapping();
Schedule::command('cards:settle-operations')->everyFiveMinutes()->withoutOverlapping();

// Dollar card charges, declines and refunds (no Swychr webhook): alert the customer.
Schedule::command('cards:sync-activity')->everyFiveMinutes()->withoutOverlapping()->onOneServer();
Schedule::command('bills:resolve-pending')->everyFiveMinutes()->withoutOverlapping();

// Wallet versus VFD. A wallet higher than its VFD account (nothing in flight) is frozen.
// Every 30 minutes: customers active in the last 48 hours.
Schedule::command('reconcile:vfd --active')->everyThirtyMinutes()->withoutOverlapping()->onOneServer();
// Every night: every customer (catches dormant accounts the 30-minute run skips).
Schedule::command('reconcile:vfd')->timezone('Africa/Lagos')->dailyAt('03:10')->withoutOverlapping(120)->onOneServer();

// Corporate account versus what SecureVest owes. Daily summary email; alert if short or dropping fast.
Schedule::command('reconcile:check-pool')->timezone('Africa/Lagos')->dailyAt('07:05')->withoutOverlapping()->onOneServer();
