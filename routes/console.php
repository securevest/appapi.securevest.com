<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

Schedule::command('transactions:verify-integrity')->hourly();

Schedule::command('savings:process-contributions')->hourly();
Schedule::command('savings:process-matured-fixed-plans')->dailyAt('01:15');
Schedule::command('savings:accrue-flexi-interest')->dailyAt('00:30');
Schedule::command('bills:resolve-pending')->everyFiveMinutes();

Schedule::command('transactions:verify-chains')->daily();

Schedule::command('aml:monitor')->everyFifteenMinutes()->withoutOverlapping();
Schedule::command('aml:score-customers')->hourly()->withoutOverlapping();

Schedule::command('vfd:settle-pending')->everyFiveMinutes()->withoutOverlapping();
Schedule::command('vfd:process-inward-credits')->everyFiveMinutes()->withoutOverlapping();

Schedule::command('transfers:sweep-fees')->everyFiveMinutes()->withoutOverlapping();

Schedule::command('fx:settle-conversions')->everyFiveMinutes()->withoutOverlapping();

Schedule::command('cards:settle-operations')->everyFiveMinutes()->withoutOverlapping();

Schedule::command('reconcile:vfd')->dailyAt('02:30')->withoutOverlapping();

Schedule::command('bills:resolve-pending')->everyFiveMinutes()->withoutOverlapping();