<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

Schedule::command('transactions:verify-integrity')->hourly();

Schedule::command('savings:process-contributions')->dailyAt('01:00');
Schedule::command('savings:process-matured-fixed-plans')->dailyAt('01:15');
Schedule::command('savings:accrue-flexi-interest')->dailyAt('00:30');


// scs