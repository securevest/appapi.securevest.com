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
Schedule::command('bills:resolve-pending')->everyFiveMinutes()->withoutOverlapping();

// Daily wallet-versus-VFD check
Schedule::command('reconcile:vfd')->dailyAt('02:30')->withoutOverlapping();
